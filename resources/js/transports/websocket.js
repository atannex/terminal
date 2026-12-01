/**
 * Output pushed over WebSockets (Laravel Reverb, or any Pusher-protocol
 * server). One connection per page, one private channel per session,
 * joined with the package's own channel authorization (only the session's
 * owner may). Events: "output" {from, to, data} and "ended" {code, reason}.
 */
import Pusher from "pusher-js";
import { decode } from "../api.js";

const clients = new Map();

/** The page's connection to this server (made once, shared by its tabs). */
function client(api, config) {
    const key = `${config.key}@${config.host}:${config.port}`;
    if (!clients.has(key)) {
        clients.set(key, new Pusher(config.key, {
            cluster: "mt1",
            wsHost: config.host,
            wsPort: config.port,
            wssPort: config.port,
            forceTLS: Boolean(config.tls),
            enabledTransports: ["ws", "wss"],
            disableStats: true,
            activityTimeout: 30000,
            pongTimeout: 10000,
            // Joined with the package's own authorization (POST /sessions/{id}/channel): only the session's owner may.
            channelAuthorization: {
                customHandler: async ({ socketId, channelName }, callback) => {
                    const id = channelName.replace(/^private-terminal-session\./, "");
                    try {
                        const answer = await api.json("POST", api.url("session", id) + "/channel", { socket_id: socketId, channel_name: channelName });
                        answer.ok ? callback(null, answer.data) : callback(new Error(answer.data.message || `HTTP ${answer.status}`), null);
                    } catch (error) {
                        callback(error, null);
                    }
                },
            },
        }));
    }
    return clients.get(key);
}

/**
 * Subscribes to a session's channel.
 *
 * @returns {{close: () => void, connected: () => boolean}}
 */
export function subscribe(api, id, config, { onChunk, onEnded, onReady, onDown }) {
    const pusher = client(api, config);

    const channel = pusher.subscribe(config.channel);
    channel.bind("pusher:subscription_succeeded", () => onReady?.());
    channel.bind("pusher:subscription_error", () => onDown?.("refused"));
    channel.bind(config.event || "output", (message) => {
        const data = typeof message === "string" ? JSON.parse(message) : message;
        onChunk({ from: data.from, to: data.to, bytes: decode(data.data) });
    });
    channel.bind("ended", (message) => onEnded?.(typeof message === "string" ? JSON.parse(message) : message));

    const onState = ({ current }) => {
        if (current === "connecting" || current === "unavailable" || current === "failed" || current === "disconnected") onDown?.(current);
        if (current === "connected" && channel.subscribed) onReady?.();
    };
    pusher.connection.bind("state_change", onState);

    return {
        connected: () => pusher.connection.state === "connected" && channel.subscribed,
        close() {
            pusher.connection.unbind("state_change", onState);
            pusher.unsubscribe(config.channel);
        },
    };
}
