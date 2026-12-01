/**
 * An xterm.js screen in a pane, sized to it, with clickable links, and
 * Ctrl+C copying when text is selected (and interrupting when it isn't).
 */
import { Terminal } from "@xterm/xterm";
import { FitAddon } from "@xterm/addon-fit";
import { WebLinksAddon } from "@xterm/addon-web-links";

export function createScreen(pane, theme = {}) {
    const term = new Terminal({
        allowProposedApi: true,
        convertEol: false,
        cursorBlink: true,
        fontFamily: theme.font_family || 'ui-monospace, "SFMono-Regular", Menlo, Consolas, monospace',
        fontSize: Number(theme.font_size) || 13,
        lineHeight: Number(theme.line_height) || 1.25,
        scrollback: 10000,
        macOptionIsMeta: true,
        theme: {
            background: theme.background || "#0b0d12",
            foreground: theme.foreground || "#e6e8ee",
            cursor: theme.cursor || "#7aa2ff",
            cursorAccent: theme.background || "#0b0d12",
            selectionBackground: theme.selection || "#3355aa66",
            black: "#1b1e27",
            red: "#ff5c7a",
            green: "#3ee6a8",
            yellow: "#f7c96b",
            blue: "#7aa2ff",
            magenta: "#c49bff",
            cyan: "#4fd6ff",
            white: "#dfe3ec",
            brightBlack: "#5b6275",
            brightRed: "#ff8099",
            brightGreen: "#7af0c2",
            brightYellow: "#ffdc92",
            brightBlue: "#a5c0ff",
            brightMagenta: "#dabdff",
            brightCyan: "#8be6ff",
            brightWhite: "#ffffff",
        },
    });

    const fit = new FitAddon();
    term.loadAddon(fit);
    term.loadAddon(new WebLinksAddon((event, uri) => window.open(uri, "_blank", "noopener")));
    term.open(pane);

    term.attachCustomKeyEventHandler((event) => {
        const mod = event.ctrlKey || event.metaKey;
        if (event.type === "keydown" && mod && event.key.toLowerCase() === "c" && term.hasSelection()) {
            navigator.clipboard?.writeText(term.getSelection()).catch(() => {});
            term.clearSelection();
            return false;
        }
        // Ctrl+Shift+C / Ctrl+Shift+V, as in desktop terminals.
        if (event.type === "keydown" && event.ctrlKey && event.shiftKey && event.key.toLowerCase() === "c") {
            if (term.hasSelection()) navigator.clipboard?.writeText(term.getSelection()).catch(() => {});
            return false;
        }
        if (event.type === "keydown" && event.ctrlKey && event.shiftKey && event.key.toLowerCase() === "v") {
            navigator.clipboard?.readText().then((text) => term.paste(text)).catch(() => {});
            return false;
        }
        return true;
    });

    const refit = () => {
        if (pane.offsetParent === null) return; // hidden tab: sized when shown
        try {
            fit.fit();
        } catch {
            // Not laid out yet.
        }
    };
    const observer = new ResizeObserver(() => refit());
    observer.observe(pane);
    refit();

    return {
        term,
        refit,
        dispose() {
            observer.disconnect();
            term.dispose();
        },
    };
}

/** A dim line from the terminal itself (not the shell). */
export function note(term, text, tone = "dim") {
    const color = { dim: "2", warn: "33", error: "31", ok: "32" }[tone] || "2";
    term.write(`\r\n\x1b[${color}m${text}\x1b[0m\r\n`);
}
