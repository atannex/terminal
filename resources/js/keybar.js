/**
 * Keys a phone or tablet keyboard doesn't have: Esc, Tab, Ctrl (sticky, for
 * the next key), arrows, Ctrl+C and Ctrl+D. Shown on touch screens.
 */
import { el } from "./ui.js";

const KEYS = [
    ["Esc", "\x1b"],
    ["Tab", "\t"],
    ["Ctrl", null],
    ["↑", "\x1b[A"],
    ["↓", "\x1b[B"],
    ["←", "\x1b[D"],
    ["→", "\x1b[C"],
    ["^C", "\x03"],
    ["^D", "\x04"],
];

export function keybar(send) {
    const bar = el("div", "atx-keybar", { role: "toolbar", "aria-label": "Extra keys" });
    let ctrl = false;
    let ctrlButton = null;

    for (const [label, data] of KEYS) {
        const button = el("button", "atx-key", { type: "button", tabindex: "-1" }, label);
        button.addEventListener("mousedown", (event) => event.preventDefault());
        button.addEventListener("click", () => {
            if (data === null) {
                ctrl = !ctrl;
                button.setAttribute("aria-pressed", ctrl ? "true" : "false");
                return;
            }
            send(data);
        });
        if (data === null) ctrlButton = button;
        bar.append(button);
    }

    return {
        element: bar,
        /** Turns the next typed letter into its Ctrl+ key while Ctrl is held. */
        transform(data) {
            if (!ctrl || data.length !== 1) return data;
            ctrl = false;
            ctrlButton.setAttribute("aria-pressed", "false");
            const code = data.toUpperCase().charCodeAt(0);
            return code >= 64 && code <= 95 ? String.fromCharCode(code - 64) : data;
        },
    };
}
