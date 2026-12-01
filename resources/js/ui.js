/** Small DOM helpers and the toolbar's icons (inline SVG, no icon font). */

export function el(tag, className, attributes = {}, children = null) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    for (const [key, value] of Object.entries(attributes)) node.setAttribute(key, value);
    if (typeof children === "string") node.textContent = children;
    else if (children) node.append(...[].concat(children));
    return node;
}

const paths = {
    plus: "M12 5v14M5 12h14",
    clear: "M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3",
    reconnect: "M20 11a8 8 0 1 0-2.3 5.7M20 4v7h-7",
    expand: "M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5",
    shrink: "M9 4v5H4M15 4v5h5M9 20v-5H4M15 20v-5h5",
    close: "M6 6l12 12M18 6L6 18",
    keyboard: "M3 7h18v10H3zM7 11h.01M11 11h.01M15 11h.01M8 14h8",
};

export function icon(name) {
    const svg = document.createElementNS("http://www.w3.org/2000/svg", "svg");
    svg.setAttribute("viewBox", "0 0 24 24");
    svg.setAttribute("aria-hidden", "true");
    svg.setAttribute("class", "atx-icon");
    const path = document.createElementNS("http://www.w3.org/2000/svg", "path");
    path.setAttribute("d", paths[name]);
    svg.append(path);
    return svg;
}

export function iconButton(name, label, onClick) {
    const button = el("button", "atx-icon-button", { type: "button", title: label, "aria-label": label, tabindex: "-1" }, [icon(name)]);
    button.addEventListener("mousedown", (event) => event.preventDefault()); // keep the focus in the terminal
    button.addEventListener("click", onClick);
    return button;
}
