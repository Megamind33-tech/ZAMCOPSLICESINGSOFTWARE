/** The parts of a page, as Design (PHP) keeps them. Measures are in mm, type sizes in points. */
export interface Part {
    id: string;
    type: 'text' | 'shape' | 'image' | 'qr' | 'block';
    x: number;
    y: number;
    w: number;
    h: number;
    locked: boolean;
    group: string;
    turn: number;
    text?: string;
    font?: string;
    size?: number;
    bold?: boolean;
    italic?: boolean;
    align?: string;
    colour?: string;
    accent?: string;
    spacing?: number;
    leading?: number;
    shape?: 'rect' | 'ellipse';
    fill?: string;
    stroke?: string;
    thickness?: number;
    radius?: number;
    opacity?: number;
    src?: string;
    block?: string;
}

export interface Page {
    background: { colour: string; image: string; opacity: number };
    elements: Part[];
}

export interface Box {
    x: number;
    y: number;
    w: number;
    h: number;
}

export interface Filling {
    facts: Record<string, string>;
    blocks: Record<string, string>;
    images: Record<string, string>;
    logo: string;
    signatures?: Record<string, string>;
    qr: string;
}

export const PX = 96 / 25.4;

const escape = (text: string): string => text.replace(/[&<>"']/g, (character) => `&#${character.charCodeAt(0)};`);

/** As DocumentRenderer::fill(): a line of which nothing is known is left out. */
const fill = (text: string, facts: Record<string, string>): string => text
    .split('\n')
    .filter((line) => {
        const used = [...line.matchAll(/\{\{(\w+)}}/g)];

        return 0 === used.length || used.some(([, name]) => '' !== (facts[name] ?? ''));
    })
    .map((line) => line.replace(/\{\{(\w+)}}/g, (_, name: string) => facts[name] ?? '').trimEnd())
    .join('\n');

// Built as an element, so that an address can never be read as markup.
const picture = (src: string, opacity: number): HTMLImageElement => {
    const image = document.createElement('img');
    image.src = src;
    image.alt = '';
    image.draggable = false;
    Object.assign(image.style, { width: '100%', height: '100%', opacity: String(opacity) });

    return image;
};

// Built as elements too, so that no value of a part can be read as markup.
const svg = (tag: string, attributes: Record<string, string | number>): SVGElement => {
    const element = document.createElementNS('http://www.w3.org/2000/svg', tag);
    for (const [name, value] of Object.entries(attributes)) {
        element.setAttribute(name, String(value));
    }

    return element;
};

const shape = (part: Part): SVGElement => {
    const line = '' === part.stroke ? 0 : Math.min(part.thickness ?? 0, part.w, part.h);
    const look = { fill: part.fill || 'none', stroke: part.stroke || 'none', 'stroke-width': line, opacity: part.opacity ?? 1 };
    const width = part.w - line;
    const height = part.h - line;
    const radius = Math.min(part.radius ?? 0, width / 2, height / 2);

    const outline = (paint: Record<string, string | number>): SVGElement => 'ellipse' === part.shape
        ? svg('ellipse', { cx: part.w / 2, cy: part.h / 2, rx: width / 2, ry: height / 2, ...paint })
        : svg('rect', { x: line / 2, y: line / 2, width, height, rx: radius, ry: radius, ...paint });

    const root = svg('svg', { viewBox: `0 0 ${part.w} ${part.h}`, preserveAspectRatio: 'none' });
    root.append(outline(look));
    // One can click through a frame, and its thin line is easier to hit than it looks.
    if ('' === part.fill) {
        root.append(outline({ class: 'grip', fill: 'none', stroke: 'transparent', 'stroke-width': 3 }));
    }

    return root;
};

export const typeStyle = (part: Part): string => `font-family:${part.font};font-size:${part.size}pt;line-height:${part.leading};letter-spacing:${part.spacing}pt;color:${part.colour};text-align:${part.align};font-weight:${part.bold ? 'bold' : 'normal'};font-style:${part.italic ? 'italic' : 'normal'};`;

export const place = (node: HTMLElement, part: Box & { turn?: number }): void => {
    Object.assign(node.style, { transform: part.turn ? `rotate(${part.turn}deg)` : '', left: `${part.x}mm`, top: `${part.y}mm`, width: `${part.w}mm`, height: `${part.h}mm` });
};

/** What a part looks like, as DocumentRenderer::render() lays it out for the PDF. */
export const draw = (part: Part, filling: Filling): HTMLElement => {
    const node = document.createElement('div');
    const inside = document.createElement('div');
    node.className = 'shape' === part.type && '' === part.fill ? 'part hollow' : 'part';
    node.dataset.id = part.id;
    place(node, part);
    node.append(inside);

    if ('text' === part.type) {
        inside.style.cssText = typeStyle(part);
        inside.innerHTML = escape(fill(part.text ?? '', filling.facts)).replace(/\n/g, '<br>') || '&nbsp;';
    } else if ('block' === part.type) {
        inside.style.cssText = `font-size:${part.size}pt`;
        // Made by the server, which escapes what is filled in.
        inside.innerHTML = (filling.blocks[part.block ?? ''] ?? '').replace(/#main/g, part.colour ?? '').replace(/#accent/g, part.accent ?? '');
    } else {
        inside.className = 'whole';
        if ('shape' === part.type) {
            inside.append(shape(part));
        } else {
            const src = 'qr' === part.type ? filling.qr : 'logo' === part.src ? filling.logo : filling.images[part.src ?? ''] ?? filling.signatures?.[part.src ?? ''] ?? '';
            const image = picture(src, part.opacity ?? 1);
            if ('signaturegm' === part.src || 'signaturepacra' === part.src) {
                Object.assign(image.style, { objectFit: 'contain', objectPosition: 'bottom' });
            }
            inside.append(image);
        }
    }

    return node;
};

/** The room a part takes up, which is more than its box when it is turned. */
export const bounds = (part: Part): Box => {
    const angle = (part.turn * Math.PI) / 180;
    const [sin, cos] = [Math.abs(Math.sin(angle)), Math.abs(Math.cos(angle))];
    const [w, h] = [part.w * cos + part.h * sin, part.w * sin + part.h * cos];

    return { x: part.x + (part.w - w) / 2, y: part.y + (part.h - h) / 2, w, h };
};

const hex = (colour: string): string => {
    const [red, green, blue, alpha = '1'] = colour.match(/[\d.]+/g) ?? [];

    return undefined === blue || 0 === Number(alpha) ? '' : `#${[red, green, blue].map((value) => Number(value).toString(16).padStart(2, '0')).join('')}`;
};

/** Text that is longer than its box is printed smaller, so it is shown smaller. Returns the height it would need, in mm. */
export const shrink = (node: HTMLElement, part: Part): number => {
    const inside = node.firstElementChild as HTMLElement;
    const needed = (inside.offsetHeight / node.offsetHeight) * part.h;

    if (part.size && Number.isFinite(needed)) {
        for (let share = 0.97; share > 0.2 && inside.offsetHeight > node.offsetHeight + 1; share -= 0.03) {
            inside.style.fontSize = `${part.size * share}pt`;
        }
    }

    return needed;
};

/** The words and boxes that a ready-made part, such as the licence details, is made of. */
export const takeApart = (part: Part, page: HTMLElement, filling: Filling, names: Record<string, string>, perMm: number): Partial<Part>[] => {
    const node = draw(part, filling);
    // Laid out with the example, worded with the names of the facts.
    const named = document.createElement('div');
    named.innerHTML = names[part.block ?? ''] ?? '';
    const words = [...named.querySelectorAll('td')].map((cell) => cell.textContent?.trim() ?? '');
    node.style.visibility = 'hidden';
    page.append(node);
    shrink(node, part);
    const from = node.getBoundingClientRect();
    const box = (element: Element | Range): Box => {
        const { left, top, width, height } = element.getBoundingClientRect();

        return { x: part.x + (left - from.left) / perMm, y: part.y + (top - from.top) / perMm, w: width / perMm, h: height / perMm };
    };
    const shapes: Partial<Part>[] = [];
    const texts: Partial<Part>[] = [];
    let cell = -1;

    for (const element of node.querySelectorAll<HTMLElement>('tr, td')) {
        const style = getComputedStyle(element);
        const fill = hex(style.backgroundColor);
        const line = parseFloat(style.borderBottomWidth);
        const at = box(element);

        if ('' !== fill) {
            // A little over the next one, or the page shines through between them.
            shapes.push({ type: 'shape', ...at, h: at.h + 0.3, shape: 'rect', fill, stroke: '', thickness: 0.5, radius: 0, opacity: 1 });
        }

        if (line > 0) {
            shapes.push({ type: 'shape', ...at, y: at.y + at.h - line / PX, h: Math.max(0.3, line / PX), shape: 'rect', fill: hex(style.borderBottomColor), stroke: '', thickness: 0.5, radius: 0, opacity: 1 });
        }

        if ('TD' !== element.tagName) {
            continue;
        }

        cell++;

        // Often there is none, and then its label must not stay behind.
        const optional = /^\{\{(previously_paid|credit)}}$/;

        if ('' !== element.textContent?.trim() && !optional.test(words[cell + 1] ?? '')) {
            const [right, left] = [style.paddingRight, style.paddingLeft].map((padding) => parseFloat(padding) / PX);
            const size = parseFloat(style.fontSize);
            const leading = parseFloat(style.lineHeight) / size || 1.3;
            const range = document.createRange();
            range.selectNodeContents(element);
            const seen = box(range);
            const line = (size * leading) / PX;
            const h = Math.max(1, Math.round(seen.h / line)) * line;
            const label = optional.test(words[cell]) ? `${words[cell - 1]}: ` : '';
            const more = '' === label ? 0 : at.w / 2;
            texts.push({
                type: 'text',
                x: at.x + left - more, y: seen.y + (seen.h - h) / 2, w: at.w - left - right + more, h,
                text: label + words[cell], font: 'freesans', size: Math.round(size * 7.5) / 10, bold: Number(style.fontWeight) > 500, italic: false,
                align: 'right' === style.textAlign ? 'right' : 'left', colour: hex(style.color) || '#111111',
                spacing: Math.round((parseFloat(style.letterSpacing) || 0) * 7.5) / 10, leading: Math.round(leading * 100) / 100,
            });
        }
    }

    node.remove();

    return [...shapes, ...texts];
};
