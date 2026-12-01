/**
 * Requests to the package's routes, with the CSRF token, and the answers
 * that mean "ask the person again": 423 (the password re-check lapsed)
 * goes to the password page, 401/419 (signed out, page expired) reloads.
 */
export class Api {
    constructor(config) {
        this.config = config;
    }

    url(name, id = null, query = null) {
        let url = name === "session" ? this.config.urls.session.replace("__ID__", id) : this.config.urls[name];
        if (query) url += "?" + new URLSearchParams(query).toString();
        return url;
    }

    headers(extra = {}) {
        return {
            Accept: "application/json",
            "X-CSRF-TOKEN": this.config.csrf,
            "X-Requested-With": "XMLHttpRequest",
            ...extra,
        };
    }

    /** @returns {Promise<{ok: boolean, status: number, data: any}>} */
    async json(method, url, body = undefined, signal = undefined) {
        const response = await fetch(url, {
            method,
            credentials: "same-origin",
            headers: this.headers(body === undefined ? {} : { "Content-Type": "application/json" }),
            body: body === undefined ? undefined : JSON.stringify(body),
            signal,
        });
        this.guard(response.status);
        const data = await response.json().catch(() => ({}));
        return { ok: response.ok, status: response.status, data };
    }

    /** Keystrokes as the raw body (a form field would lose a trailing Enter to the server's TrimStrings). */
    async send(url, text) {
        const response = await fetch(url, {
            method: "POST",
            credentials: "same-origin",
            headers: this.headers({ "Content-Type": "application/octet-stream" }),
            body: new TextEncoder().encode(text),
        });
        this.guard(response.status);
        const data = await response.json().catch(() => ({}));
        return { ok: response.ok, status: response.status, data };
    }

    /** A raw fetch (for streams); the caller reads the body. */
    async raw(method, url, body = undefined, signal = undefined, accept = "application/json") {
        const response = await fetch(url, {
            method,
            credentials: "same-origin",
            cache: "no-store",
            headers: this.headers({ Accept: accept, ...(body === undefined ? {} : { "Content-Type": "application/json" }) }),
            body: body === undefined ? undefined : JSON.stringify(body),
            signal,
        });
        this.guard(response.status);
        return response;
    }

    guard(status) {
        if (status === 423) {
            window.location.href = this.config.urls.confirm;
            throw new AuthError(status);
        }
        if (status === 401 || status === 419) {
            window.location.reload();
            throw new AuthError(status);
        }
    }
}

export class AuthError extends Error {
    constructor(status) {
        super(`Authentication needed (${status})`);
        this.name = "AuthError";
    }
}

/** base64 → bytes, for output (xterm puts split UTF-8 back together across writes). */
export function decode(base64) {
    const binary = atob(base64);
    const bytes = new Uint8Array(binary.length);
    for (let i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i);
    return bytes;
}

export const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

/** This browser's memory; it may be unavailable (a private window), and then nothing is kept. */
export function storage(key, area = "local") {
    const store = () => (area === "session" ? window.sessionStorage : window.localStorage);
    return {
        get(name, fallback = null) {
            try {
                const value = JSON.parse(store().getItem(`${key}:${name}`));
                return value ?? fallback;
            } catch {
                return fallback;
            }
        },
        set(name, value) {
            try {
                store().setItem(`${key}:${name}`, JSON.stringify(value));
            } catch {
                // Not kept: fine for this visit.
            }
        },
    };
}
