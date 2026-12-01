/**
 * Command mode in a pane, for hosts that can't keep a shell alive: the
 * line is edited here, and on Enter it is posted and its output streamed
 * back, ended by "\x1e" and {code, cwd}. The folder and history are kept
 * in this browser, so a `cd` lasts and ↑ finds yesterday's commands.
 */
import { AuthError, storage } from "./api.js";
import { createScreen, note } from "./screen.js";

const TRAILER = "\x1e";
const HISTORY = 500;

export class CommandSession {
    constructor({ api, pane, config, target, onState }) {
        this.api = api;
        this.config = config;
        this.target = target;
        this.onState = onState || (() => {});
        this.screen = createScreen(pane, config.theme);
        this.term = this.screen.term;
        this.store = storage(config.storageKey);

        this.home = config.home;
        this.cwd = this.store.get(`cwd:${target}`) || this.home;
        this.history = this.store.get("history", []);
        this.line = "";
        this.cursor = 0;
        this.recall = this.history.length;
        this.draft = "";
        this.running = null;

        this.filter = (data) => data;
        this.term.onData((data) => this.key(this.filter(data)));
    }

    open() {
        this.term.write("\x1b[2mCommand mode: each command runs on its own; programs that need a live terminal (vim, top, prompts) won't work here.\x1b[0m\r\n");
        if (this.config.reason) this.term.write(`\x1b[2m${this.config.reason}\x1b[0m\r\n`);
        this.onState("ready");
        this.redraw();
    }

    prompt() {
        const where = this.cwd === this.home ? "~" : this.cwd.startsWith(this.home + "/") ? "~" + this.cwd.slice(this.home.length) : this.cwd;
        return `\x1b[1;32m➜\x1b[0m \x1b[1;34m${where}\x1b[0m $ `;
    }

    redraw() {
        this.term.write("\r\x1b[K" + this.prompt() + this.line);
        if (this.cursor < this.line.length) this.term.write(`\x1b[${this.line.length - this.cursor}D`);
    }

    fresh() {
        this.line = "";
        this.cursor = 0;
        this.recall = this.history.length;
        // A new line only if the output didn't end with one.
        this.term.write("", () => {
            if (this.term.buffer.active.cursorX !== 0) this.term.write("\r\n");
            this.redraw();
        });
    }

    insert(text) {
        this.line = this.line.slice(0, this.cursor) + text + this.line.slice(this.cursor);
        this.cursor += text.length;
        this.redraw();
    }

    remember(command) {
        if (this.history[this.history.length - 1] !== command) this.history.push(command);
        this.history = this.history.slice(-HISTORY);
        this.store.set("history", this.history);
    }

    /** Puts a command on the prompt, replacing what was typed there; Enter runs it. */
    prefill(command) {
        if (this.running) return;
        this.line = command;
        this.cursor = command.length;
        this.redraw();
        this.term.focus();
    }

    async submit() {
        const command = this.line.trim();
        this.term.write("\r\n");
        if (command === "") return this.fresh();
        this.remember(command);

        if (command === "clear" || command === "reset") {
            this.term.clear();
            this.line = "";
            this.cursor = 0;
            this.recall = this.history.length;
            return this.redraw();
        }

        this.running = new AbortController();
        this.onState("running");
        let tail = "";
        let ended = false;

        try {
            const response = await this.api.raw("POST", this.api.url("run"), { command, cwd: this.cwd, target: this.target, cols: this.term.cols }, this.running.signal, "text/plain");

            if (!response.ok) {
                const body = await response.json().catch(() => ({}));
                note(this.term, body.message || `The server answered ${response.status}.`, "error");
            } else {
                const reader = response.body.getReader();
                const decoder = new TextDecoder();
                for (;;) {
                    const { done, value } = await reader.read();
                    if (done) break;
                    const text = decoder.decode(value, { stream: true });
                    if (ended) {
                        tail += text;
                        continue;
                    }
                    const at = text.indexOf(TRAILER);
                    if (at === -1) {
                        this.term.write(text.replace(/\r?\n/g, "\r\n"));
                    } else {
                        this.term.write(text.slice(0, at).replace(/\r?\n/g, "\r\n"));
                        tail = text.slice(at + 1);
                        ended = true;
                    }
                }

                const result = JSON.parse(tail || "{}");
                if (result.cwd) {
                    this.cwd = result.cwd;
                    this.store.set(`cwd:${this.target}`, this.cwd);
                }
                if (result.code) this.term.write(`\r\n\x1b[31m✗ exit ${result.code}\x1b[0m`);
            }
        } catch (error) {
            if (error instanceof AuthError) return;
            if (error.name !== "AbortError") note(this.term, `The command could not be sent: ${error.message}`, "error");
        } finally {
            this.running = null;
            this.onState("ready");
        }

        this.fresh();
    }

    /** Keys from outside the screen (the extra-keys bar). */
    input(data) {
        this.key(data);
        this.term.focus();
    }

    key(data) {
        if (this.running) {
            if (data === "\x03") {
                this.running.abort();
                this.term.write("^C");
            }
            return;
        }

        switch (data) {
            case "\r":
                return this.submit();
            case "\x7f":
            case "\b":
                if (this.cursor > 0) {
                    this.line = this.line.slice(0, this.cursor - 1) + this.line.slice(this.cursor);
                    this.cursor--;
                    this.redraw();
                }
                return;
            case "\x1b[3~":
                if (this.cursor < this.line.length) {
                    this.line = this.line.slice(0, this.cursor) + this.line.slice(this.cursor + 1);
                    this.redraw();
                }
                return;
            case "\x03":
                this.term.write("^C");
                return this.fresh();
            case "\x0c":
                this.term.clear();
                return this.redraw();
            case "\x15":
                this.line = this.line.slice(this.cursor);
                this.cursor = 0;
                return this.redraw();
            case "\x1b[A":
                if (this.recall > 0) {
                    if (this.recall === this.history.length) this.draft = this.line;
                    this.line = this.history[--this.recall];
                    this.cursor = this.line.length;
                    this.redraw();
                }
                return;
            case "\x1b[B":
                if (this.recall < this.history.length) {
                    this.line = ++this.recall === this.history.length ? this.draft : this.history[this.recall];
                    this.cursor = this.line.length;
                    this.redraw();
                }
                return;
            case "\x1b[D":
                if (this.cursor > 0) {
                    this.cursor--;
                    this.term.write(data);
                }
                return;
            case "\x1b[C":
                if (this.cursor < this.line.length) {
                    this.cursor++;
                    this.term.write(data);
                }
                return;
            case "\x1b[H":
            case "\x1bOH":
            case "\x01":
                this.cursor = 0;
                return this.redraw();
            case "\x1b[F":
            case "\x1bOF":
            case "\x05":
                this.cursor = this.line.length;
                return this.redraw();
        }

        if (data.startsWith("\x1b")) return;

        // Typing or a paste: a pasted line break runs what is before it.
        const lines = data.replace(/\r\n?/g, "\n").split("\n");
        this.insert(lines[0].replace(/[\x00-\x1f]/g, ""));
        if (lines.length > 1) this.submit();
    }

    clear() {
        this.term.clear();
        this.term.focus();
    }

    reconnect() {
        this.term.focus();
    }

    focus() {
        this.screen.refit();
        this.term.focus();
    }

    async close() {
        this.running?.abort();
        this.screen.dispose();
    }
}
