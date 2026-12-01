/**
 * A live session in a pane: a shell on a PTY on the server. Keystrokes go
 * up in order, one request at a time (batched while one is in flight).
 * Output comes down through the configured transport (websocket, stream or
 * poll) as chunks marked with byte offsets: each is applied once, in order;
 * one that starts past what we have means a gap, filled over HTTP. A tab
 * that reloads reattaches and replays what the server still keeps.
 */
import { AuthError, sleep } from "./api.js";
import { createScreen, note } from "./screen.js";
import { poll, stream } from "./transports/http.js";
import { subscribe } from "./transports/websocket.js";

const HEARTBEAT = 30000;

export class LiveSession {
    constructor({ api, pane, config, target, onState, onSession, onUnavailable, onTitle }) {
        this.api = api;
        this.config = config;
        this.target = target;
        this.onState = onState || (() => {});
        this.onSession = onSession || (() => {});
        this.onUnavailable = onUnavailable || (() => {});
        this.onTitle = onTitle || (() => {});

        this.screen = createScreen(pane, config.theme);
        this.term = this.screen.term;
        this.id = null;
        this.offset = 0;
        this.queue = "";
        this.sending = false;
        this.ended = false;
        this.closed = false;
        this.controller = null;
        this.socket = null;
        this.filling = null;
        this.heartbeat = null;
        this.transport = config.transport;

        this.filter = (data) => data;
        this.term.onData((data) => this.type(this.filter(data)));
        this.term.onBinary((data) => this.type(data));
        this.term.onTitleChange((title) => this.onTitle(title));

        let resizeTimer = null;
        this.term.onResize(({ cols, rows }) => {
            clearTimeout(resizeTimer);
            resizeTimer = setTimeout(() => this.resize(cols, rows), 120);
        });
    }

    /** Starts a new shell on the target, or reattaches to a running one (id). */
    async open(id = null) {
        this.ended = false;
        this.closed = false;
        this.onState("connecting");

        let answer;
        try {
            answer = id
                ? await this.api.json("GET", this.api.url("session", id))
                : await this.api.json("POST", this.api.url("sessions"), { target: this.target, cols: this.term.cols, rows: this.term.rows });
        } catch (error) {
            if (error instanceof AuthError) return;
            note(this.term, `Could not reach the server: ${error.message}`, "error");
            return this.onState("offline");
        }

        if (!answer.ok) {
            note(this.term, answer.data.message || `The server answered ${answer.status}.`, answer.status === 429 ? "warn" : "error");
            this.onState("failed");
            if (answer.data.mode === "command") this.onUnavailable(answer.data.message);
            return;
        }

        const { session, transport } = answer.data;
        this.id = session.id;
        this.offset = 0;
        this.onSession(session);

        if (id) {
            if (!session.running) return this.finish(session);
            // A reattached shell still has the size of the screen it last had.
            this.resize(this.term.cols, this.term.rows);
        }

        this.follow(transport);
    }

    /** Applies a chunk of output once, in order; a chunk past what we have means a gap to fill first. */
    apply({ from, to, bytes }, viaHttp = false) {
        if (to <= this.offset) return;
        if (from > this.offset && !viaHttp) {
            this.fill();
            return;
        }
        // From HTTP, a start past ours means the server no longer keeps that output: carry on from there.
        this.term.write(from < this.offset ? bytes.subarray(this.offset - from) : bytes);
        this.offset = to;
    }

    /** Reads over HTTP until caught up (used to fill gaps and to catch up after joining a channel). */
    fill() {
        if (this.filling) return this.filling;
        this.filling = (async () => {
            try {
                for (let i = 0; i < 50 && !this.closed; i++) {
                    const result = await poll(this.api, this.id, this.offset, { onChunk: (chunk) => this.apply(chunk, true) });
                    if (result.ended) return this.finish(result.ended);
                    if (!result.data) return;
                }
            } catch (error) {
                if (error.status === 404) this.gone();
            } finally {
                this.filling = null;
            }
        })();
        return this.filling;
    }

    /** Keeps output coming until the session ends or the pane closes, switching transports as needed. */
    async follow(transport) {
        if (transport?.driver === "websocket" && this.transport !== "poll" && this.transport !== "stream") {
            if (await this.viaSocket(transport)) return;
            note(this.term, "WebSocket unavailable: using HTTP.", "dim");
            this.transport = "stream";
        }

        let failures = 0;
        while (!this.closed && !this.ended) {
            try {
                this.controller = new AbortController();
                if (this.transport === "poll") {
                    await this.pollLoop();
                } else {
                    const result = await stream(this.api, this.id, this.offset, {
                        onChunk: (chunk) => this.apply(chunk, true),
                        onLive: () => this.onState("live"),
                        signal: this.controller.signal,
                    });
                    if (result.ended) return this.finish(result.ended);
                    if (result.buffered) this.transport = "poll";
                }
                failures = 0;
            } catch (error) {
                if (error instanceof AuthError || this.closed) return;
                if (error.name === "AbortError") continue;
                if (error.status === 404) return this.gone();
                failures++;
                this.onState("reconnecting");
                await sleep(Math.min(5000, 500 * failures));
            }
        }
    }

    async pollLoop() {
        this.onState("live");
        let wait = 40;
        while (!this.closed && !this.ended) {
            const result = await poll(this.api, this.id, this.offset, { onChunk: (chunk) => this.apply(chunk, true), signal: this.controller.signal });
            if (result.ended) return this.finish(result.ended);
            wait = result.data ? 30 : Math.min(wait * 2, document.hidden ? 2000 : 400);
            await sleep(wait);
        }
    }

    /** WebSocket: join the channel, catch up over HTTP, then take pushed output. Resolves false if it never connects. */
    viaSocket(transport) {
        return new Promise((resolve) => {
            let settled = false;
            const settle = (value) => {
                if (!settled) {
                    settled = true;
                    resolve(value);
                }
            };
            const timer = setTimeout(() => {
                this.socket?.close();
                this.socket = null;
                settle(false);
            }, 6000);

            this.socket = subscribe(this.api, this.id, transport, {
                onChunk: (chunk) => this.apply(chunk),
                onEnded: () => this.fill().then(() => this.refresh()),
                onReady: () => {
                    clearTimeout(timer);
                    this.onState("live");
                    this.fill();
                    this.beat();
                    settle(true);
                },
                onDown: () => {
                    if (settled) this.bridge();
                },
            });
        });
    }

    /** The socket dropped: keep up over HTTP (polling) until it is back, then let it carry on. */
    async bridge() {
        if (this.bridging) return;
        this.bridging = true;
        this.onState("reconnecting");

        let wait = 150;
        while (!this.closed && !this.ended && !this.socket?.connected()) {
            const before = this.offset;
            await this.fill();
            wait = this.offset > before ? 150 : Math.min(wait * 2, 1000);
            await sleep(wait);
        }

        this.bridging = false;
        if (!this.closed && !this.ended) {
            await this.fill();
            this.onState("live");
        }
    }

    /** With WebSockets nothing else tells the server we are still here, or shows us a gap at the end. */
    beat() {
        clearInterval(this.heartbeat);
        this.heartbeat = setInterval(async () => {
            if (this.closed || this.ended) return clearInterval(this.heartbeat);
            try {
                const answer = await this.api.json("POST", this.api.url("session", this.id) + "/heartbeat");
                if (answer.status === 404) return this.gone();
                if (!answer.data.running || answer.data.offset > this.offset) await this.fill();
                if (!answer.data.running) this.refresh();
                if (this.socket?.connected()) this.onState("live");
            } catch {
                // The next beat will try again.
            }
        }, HEARTBEAT);
    }

    async refresh() {
        try {
            const answer = await this.api.json("GET", this.api.url("session", this.id));
            if (answer.ok && !answer.data.session.running) this.finish(answer.data.session);
        } catch {
            // Not now.
        }
    }

    /** Keys from outside the screen (the extra-keys bar). */
    input(data) {
        this.type(data);
        this.term.focus();
    }

    type(data) {
        if (this.ended) {
            if (data === "\r") this.restart();
            return;
        }
        if (!this.id) return;

        this.queue += data;
        if (!this.sending) this.send();
    }

    async send() {
        this.sending = true;
        try {
            while (this.queue && !this.ended && !this.closed) {
                const data = this.queue;
                this.queue = "";
                const answer = await this.api.send(this.api.url("session", this.id) + "/input", data);
                if (answer.status === 410) return this.finish(answer.data.session);
                if (answer.status === 404) return this.gone();
                if (!answer.ok) note(this.term, answer.data.message || `Typing could not be sent (${answer.status}).`, "error");
            }
        } catch (error) {
            if (!(error instanceof AuthError)) note(this.term, `Typing could not be sent: ${error.message}`, "error");
        } finally {
            this.sending = false;
        }
    }

    async resize(cols, rows) {
        if (!this.id || this.ended) return;
        try {
            await this.api.json("POST", this.api.url("session", this.id) + "/resize", { cols, rows });
        } catch {
            // The next resize will try again.
        }
    }

    finish(session) {
        if (this.ended) return;
        const status = session?.status;
        if (status === "lost") {
            note(this.term, "The server stopped this session. This host may not allow processes to keep running in the background.", "warn");
            this.onUnavailable("The host stopped the background session.");
        } else {
            const code = session?.exit_code ?? 0;
            const why = { expired: " (expired)", terminated: " (closed)", failed: " (failed)" }[status] || "";
            note(this.term, `[process exited with code ${code}${why}] Press Enter to start a new shell.`, code === 0 ? "dim" : "warn");
        }
        this.end();
    }

    gone() {
        note(this.term, "This session is gone (it timed out or was closed). Press Enter for a new one.", "warn");
        this.end();
    }

    end() {
        this.ended = true;
        this.controller?.abort();
        this.socket?.close();
        this.socket = null;
        clearInterval(this.heartbeat);
        this.onState("ended");
    }

    async restart() {
        this.term.reset();
        this.transport = this.config.transport;
        await this.open();
    }

    async reconnect() {
        this.controller?.abort();
        this.socket?.close();
        this.socket = null;
        clearInterval(this.heartbeat);
        this.transport = this.config.transport;
        if (this.ended || !this.id) return this.restart();
        this.term.reset();
        await this.open(this.id);
    }

    /** Puts a command on the prompt, replacing what was typed there; Enter runs it. */
    prefill(command) {
        if (this.ended) return;
        this.type("\x05\x15" + command); // End, then Ctrl+U: clear the line first
        this.term.focus();
    }

    clear() {
        this.term.clear();
        this.term.focus();
    }

    focus() {
        this.screen.refit();
        this.term.focus();
    }

    /** Closes the tab: ends the shell on the server too. */
    async close() {
        this.closed = true;
        this.controller?.abort();
        this.socket?.close();
        clearInterval(this.heartbeat);
        if (this.id && !this.ended) {
            try {
                await this.api.json("DELETE", this.api.url("session", this.id));
            } catch {
                // It will time out by itself.
            }
        }
        this.screen.dispose();
    }
}

