/**
 * Output over plain HTTP. stream(): one response of server-sent events,
 * held open by the server (~20 s), resolving when it ends; it reports
 * "buffered" if nothing arrives in time (a proxy holding it back). poll():
 * one short request. Both hand chunks ({from, to, bytes}) to onChunk.
 */
import { decode } from "../api.js";

const HELLO_TIMEOUT = 3500;

/** @returns {Promise<{ended?: object, buffered?: boolean}>} */
export async function stream(api, id, offset, { onChunk, onLive, signal }) {
    const controller = new AbortController();
    const abort = () => controller.abort("closed");
    signal?.addEventListener("abort", abort);

    let hello = false;
    const timer = setTimeout(() => hello || controller.abort("buffered"), HELLO_TIMEOUT);

    try {
        const response = await api.raw("GET", api.url("session", id) + `/stream?offset=${offset}`, undefined, controller.signal, "text/event-stream");
        if (!response.ok) throw httpError(response.status);

        const reader = response.body.getReader();
        const decoder = new TextDecoder();
        let buffer = "";

        for (;;) {
            const { done, value } = await reader.read();
            if (done) break;
            buffer += decoder.decode(value, { stream: true });

            let end;
            while ((end = buffer.indexOf("\n\n")) !== -1) {
                const event = parse(buffer.slice(0, end));
                buffer = buffer.slice(end + 2);
                if (!event) continue;

                if (event.name === "hello") {
                    hello = true;
                    clearTimeout(timer);
                    onLive?.();
                } else if (event.name === "output") {
                    onChunk({ from: event.data.from, to: event.data.to, bytes: decode(event.data.data) });
                } else if (event.name === "exit") {
                    return { ended: event.data.session };
                }
            }
        }

        return hello ? {} : { buffered: true };
    } catch (error) {
        if (controller.signal.reason === "buffered") return { buffered: true };
        throw error;
    } finally {
        clearTimeout(timer);
        signal?.removeEventListener("abort", abort);
    }
}

/** @returns {Promise<{data: boolean, ended?: object}>} */
export async function poll(api, id, offset, { onChunk, signal }) {
    const answer = await api.json("GET", api.url("session", id) + `/output?offset=${offset}`, undefined, signal);
    if (!answer.ok) throw httpError(answer.status);

    const { from, offset: to, data, running, session } = answer.data;
    if (data) onChunk({ from, to, bytes: decode(data) });

    return { data: Boolean(data), ended: running ? undefined : session };
}

export function httpError(status) {
    const error = new Error(`HTTP ${status}`);
    error.status = status;
    return error;
}

function parse(block) {
    let name = "message";
    const data = [];
    for (const line of block.split("\n")) {
        if (line.startsWith(":")) continue;
        if (line.startsWith("event:")) name = line.slice(6).trim();
        else if (line.startsWith("data:")) data.push(line.slice(5).trimStart());
    }
    if (!data.length) return null;
    try {
        return { name, data: JSON.parse(data.join("\n")) };
    } catch {
        return null;
    }
}
