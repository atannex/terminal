/**
 * atannex/terminal in the browser: turns each [data-terminal] (the
 * <x-terminal /> component and the /terminal page) into a TerminalApp.
 * Works without any framework, and inside Livewire and Turbo pages.
 */
import "@xterm/xterm/css/xterm.css";
import "../css/terminal.css";
import { TerminalApp } from "./app.js";

function boot() {
    document.querySelectorAll("[data-terminal]:not(.atx-ready)").forEach((root) => {
        try {
            new TerminalApp(root, JSON.parse(root.dataset.terminal));
        } catch (error) {
            root.textContent = `The terminal could not start: ${error.message}`;
        }
    });
}

if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
else boot();

document.addEventListener("livewire:navigated", boot);
document.addEventListener("turbo:load", boot);
