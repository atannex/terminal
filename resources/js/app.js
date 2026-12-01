/**
 * One terminal on the page (the /terminal page or an <x-terminal />): a
 * toolbar with the tabs, a new-tab button (with the targets this user may
 * open), clear, reconnect, full screen and close; the shortcut buttons;
 * the screens; extra keys on touch screens; and a status line. Live
 * sessions where the server allows them, command mode where it doesn't.
 * The open tabs are remembered for this browser tab, so a reload reattaches.
 */
import { Api, storage } from "./api.js";
import { LiveSession } from "./live.js";
import { CommandSession } from "./command.js";
import { keybar } from "./keybar.js";
import { el, iconButton } from "./ui.js";

const STATES = {
    connecting: "connecting…",
    live: "● live",
    reconnecting: "reconnecting…",
    ended: "ended",
    failed: "could not start",
    offline: "offline",
    ready: "ready",
    running: "running…",
};

export class TerminalApp {
    constructor(root, config) {
        this.root = root;
        this.config = config;
        this.api = new Api(config);
        this.mode = config.mode;
        this.tabs = [];
        this.active = null;
        this.counter = 0;
        this.memory = storage(config.storageKey, "session");
        this.touch = window.matchMedia?.("(pointer: coarse)").matches;

        this.build();
    }

    build() {
        this.root.innerHTML = "";
        this.root.classList.add("atx-ready");

        if (!this.config.targets.length) {
            this.root.append(el("div", "atx-empty", {}, "You may not open a terminal on any target."));
            return;
        }

        const live = this.mode === "interactive";
        this.bar = el("div", "atx-bar");
        this.tabList = el("div", "atx-tabs", { role: "tablist", "aria-label": "Terminals" });
        this.bar.append(this.tabList);

        if (this.config.tabs && live) {
            this.newButton = iconButton("plus", "New terminal", (event) => this.newTab(event));
            this.bar.append(this.newButton);
        }

        this.bar.append(el("div", "atx-spacer"));
        this.bar.append(
            iconButton("clear", "Clear the screen", () => this.active?.session.clear()),
            iconButton("reconnect", live ? "Reconnect" : "Focus", () => this.active?.session.reconnect()),
            (this.fullButton = iconButton("expand", "Full screen", () => this.fullscreen())),
        );
        if (live) this.bar.append(iconButton("close", "Close this terminal", () => this.active && this.remove(this.active)));

        this.badge = el("span", "atx-badge", { "data-mode": this.mode, title: live ? `A live shell (${this.config.transport})` : this.config.reason || "Each command runs on its own." }, live ? "live" : "command mode");
        this.bar.append(this.badge);

        this.shortcuts = el("div", "atx-shortcuts");
        for (const command of this.config.shortcuts) {
            // Out of the Tab order, and it only fills the prompt: Enter runs it, so no stray key or click can.
            const button = el("button", "atx-shortcut", { type: "button", tabindex: "-1", title: `Put on the prompt: ${command}` }, command);
            button.addEventListener("mousedown", (event) => event.preventDefault());
            button.addEventListener("click", () => this.active?.session.prefill(command));
            this.shortcuts.append(button);
        }

        this.panes = el("div", "atx-panes");
        this.status = el("div", "atx-status");
        this.statusTarget = el("span", "atx-status__target");
        this.statusState = el("span", "atx-status__state", { role: "status", "aria-live": "polite" });
        this.status.append(
            el("span", "atx-status__host", {}, this.config.user ? `${this.config.user} @ ${this.config.host}` : this.config.host),
            this.statusTarget,
            this.statusState,
            el("span", "atx-status__hint", {}, live ? "Ctrl+C interrupts · select + Ctrl+C copies · Ctrl+Shift+V pastes" : "↑ ↓ history · Ctrl+C stops waiting · clear"),
        );

        this.root.append(this.bar);
        if (this.config.shortcuts.length) this.root.append(this.shortcuts);
        this.root.append(this.panes);
        if (this.touch) {
            this.keys = keybar((data) => this.active?.session.input(data));
            this.root.append(this.keys.element);
        }
        this.root.append(this.status);

        document.addEventListener("fullscreenchange", () => this.fullscreenChanged());

        const saved = live ? this.memory.get("sessions", []) : [];
        saved.length ? this.reattach(saved) : this.add(null, this.config.target);
    }

    async reattach(saved) {
        let alive = [];
        try {
            const answer = await this.api.json("GET", this.api.url("sessions"));
            const running = new Map((answer.data.sessions || []).filter((s) => s.running).map((s) => [s.id, s]));
            alive = saved.map((id) => running.get(id)).filter(Boolean);
        } catch {
            alive = [];
        }

        if (!alive.length) return this.add(null, this.config.target);
        for (const session of alive.slice(0, this.config.tabs ? alive.length : 1)) this.add(session.id, session.target);
    }

    /** "+": one target opens straight away; several show a menu. */
    newTab(event) {
        if (this.config.targets.length < 2) return this.add(null, this.config.target);

        this.menu?.remove();
        this.menu = el("div", "atx-menu", { role: "menu" });
        for (const target of this.config.targets) {
            const item = el("button", "atx-menu__item", { type: "button", role: "menuitem" }, [el("span", "", {}, target.label), el("small", "", {}, target.driver)]);
            item.addEventListener("click", () => {
                this.menu.remove();
                this.add(null, target.name);
            });
            this.menu.append(item);
        }
        this.bar.append(this.menu);
        const close = (e) => {
            if (!this.menu?.contains(e.target) && e.target !== event.currentTarget) {
                this.menu?.remove();
                document.removeEventListener("pointerdown", close);
            }
        };
        document.addEventListener("pointerdown", close);
    }

    add(sessionId, targetName) {
        if (!this.config.tabs && this.tabs.length) return;

        const target = this.config.targets.find((t) => t.name === targetName) || this.config.targets[0];
        const number = ++this.counter;
        const pane = el("div", "atx-pane", { role: "tabpanel" });
        this.panes.append(pane);

        const tab = { number, pane, target, title: this.mode === "interactive" ? `${target.label} ${number}` : `${target.label}`, id: sessionId };
        tab.label = el("span", "atx-tab__label", {}, tab.title);
        tab.dot = el("span", "atx-tab__dot");
        tab.button = el("button", "atx-tab", { type: "button", role: "tab", tabindex: "-1" }, [tab.dot, tab.label]);
        tab.button.addEventListener("click", () => this.select(tab));
        tab.button.addEventListener("auxclick", (event) => event.button === 1 && this.remove(tab));
        this.tabList.append(tab.button);
        this.tabs.push(tab);

        const onState = (state) => {
            tab.state = state;
            tab.dot.dataset.state = state;
            if (tab === this.active) this.state(state);
        };

        if (this.mode === "interactive") {
            tab.session = new LiveSession({
                api: this.api,
                pane,
                config: this.config,
                target: target.name,
                onState,
                onSession: (session) => {
                    tab.id = session.id;
                    this.save();
                },
                onTitle: (title) => {
                    tab.label.textContent = title ? title.slice(0, 40) : tab.title;
                },
                onUnavailable: (reason) => this.fallback(reason),
            });
            tab.session.open(sessionId);
        } else {
            tab.session = new CommandSession({ api: this.api, pane, config: this.config, target: target.name, onState });
            tab.session.open();
        }

        // On touch screens, a held Ctrl turns the next typed letter into its control key.
        if (this.keys) tab.session.filter = (data) => this.keys.transform(data);

        this.select(tab);
        return tab;
    }

    select(tab) {
        this.active = tab;
        for (const other of this.tabs) {
            const on = other === tab;
            other.pane.hidden = !on;
            other.button.setAttribute("aria-selected", on ? "true" : "false");
        }
        this.statusTarget.textContent = tab.target.label;
        if (tab.session) {
            requestAnimationFrame(() => tab.session.focus());
            this.state(tab.state || "connecting");
        }
    }

    async remove(tab) {
        const index = this.tabs.indexOf(tab);
        if (index === -1) return;
        this.tabs.splice(index, 1);
        tab.button.remove();
        tab.pane.remove();
        this.save();
        await tab.session?.close();
        if (!this.tabs.length) this.add(null, this.config.target);
        else if (this.active === tab) this.select(this.tabs[Math.max(0, index - 1)]);
    }

    /** The host can't keep a live shell: carry on in command mode. */
    fallback(reason) {
        if (this.mode === "command") return;
        this.mode = "command";
        this.config = { ...this.config, mode: "command", reason };
        this.memory.set("sessions", []);
        setTimeout(() => {
            for (const tab of [...this.tabs]) tab.session?.close();
            this.tabs = [];
            this.build();
        }, 2500);
    }

    fullscreen() {
        if (document.fullscreenElement) document.exitFullscreen?.();
        else if (this.root.requestFullscreen) this.root.requestFullscreen().catch(() => this.root.classList.toggle("atx-terminal--maximized"));
        else this.root.classList.toggle("atx-terminal--maximized");
    }

    fullscreenChanged() {
        const on = document.fullscreenElement === this.root;
        this.fullButton.replaceWith((this.fullButton = iconButton(on ? "shrink" : "expand", on ? "Leave full screen" : "Full screen", () => this.fullscreen())));
        requestAnimationFrame(() => this.active?.session.focus());
    }

    save() {
        this.memory.set("sessions", this.tabs.map((tab) => tab.id).filter(Boolean));
    }

    state(state) {
        this.statusState.textContent = STATES[state] || state;
        this.statusState.dataset.state = state;
    }
}
