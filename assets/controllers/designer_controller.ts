import { Controller } from '@hotwired/stimulus';
import { bounds, draw, place, PX, shrink, takeApart, typeStyle } from '../designer/draw';
import type { Box, Filling, Page, Part } from '../designer/draw';
import css from '../designer/page.css';

interface Config extends Filling {
    original: Page & { images: Record<string, string> };
    apart: Record<string, string>;
    labels: Record<string, string>;
}

type Params<T> = Event & { params: T };

const PAGE = { w: 210, h: 297 };
const round = (number: number): number => Math.round(number * 100) / 100;
const fresh = (): string => `p${Date.now().toString(36)}${Math.random().toString(36).slice(2, 8)}`;

/**
 * Draws a licence or receipt the way one makes a poster: every part can be moved, changed or taken away.
 */
/* stimulusFetch: 'lazy' */
export default class DesignerController extends Controller<HTMLElement> {
    static targets = ['design', 'form', 'host', 'stage', 'panel', 'tab', 'tools', 'layers', 'undo', 'redo', 'zoom', 'colour', 'opacity', 'pictures', 'problem', 'quick'];
    static values = { config: Object, unsaved: Boolean };

    declare designTarget: HTMLInputElement;
    declare formTarget: HTMLFormElement;
    declare hostTarget: HTMLElement;
    declare stageTarget: HTMLElement;
    declare panelTargets: HTMLElement[];
    declare tabTargets: HTMLElement[];
    declare toolsTarget: HTMLElement;
    declare layersTarget: HTMLElement;
    declare undoTarget: HTMLButtonElement;
    declare redoTarget: HTMLButtonElement;
    declare zoomTarget: HTMLElement;
    declare colourTarget: HTMLInputElement;
    declare opacityTarget: HTMLInputElement;
    declare picturesTarget: HTMLElement;
    declare problemTarget: HTMLElement;
    declare quickTarget: HTMLElement;
    declare configValue: Config;
    declare unsavedValue: boolean;

    private page!: Page;
    private filling!: Filling;
    private config!: Config;
    private sheet!: HTMLElement;
    private readonly nodes = new Map<string, HTMLElement>();
    private readonly needed = new Map<string, number>();
    private chosen = new Set<string>();
    private past: string[] = [];
    private future: string[] = [];
    private copied: Part[] = [];
    private typing: HTMLTextAreaElement | null = null;
    private scale = 1;
    private fitted = true;
    private frame = 0;
    private last = { name: '', at: 0 };
    private readonly resizes = new ResizeObserver(() => this.fitted && this.fit());

    connect(): void {
        this.config = this.configValue;
        const { images, ...page } = JSON.parse(this.designTarget.value) as Page & { images: Record<string, string> };
        this.page = page;
        this.filling = { ...this.config, images: { ...images } };

        const root = this.hostTarget.shadowRoot ?? this.hostTarget.attachShadow({ mode: 'open' });
        const style = document.createElement('style');
        style.textContent = css;
        this.sheet = document.createElement('div');
        this.sheet.className = 'page';
        root.replaceChildren(style, this.sheet);
        this.sheet.addEventListener('pointerdown', this.grab);
        this.sheet.addEventListener('dblclick', this.open);
        this.stageTarget.addEventListener('scroll', this.showQuick);
        window.addEventListener('copy', this.copying);
        window.addEventListener('paste', this.pasted);
        window.addEventListener('keydown', this.key);
        window.addEventListener('beforeunload', this.warn);

        this.past = [this.snapshot()];
        this.resizes.observe(this.stageTarget);
        this.fit();
        this.render();
        this.listPictures();
        // Until its fonts have arrived, a text can seem too long for its box.
        void document.fonts.ready.then(() => this.render());
        document.fonts.addEventListener('loadingdone', this.arrived);
    }

    disconnect(): void {
        this.resizes.disconnect();
        cancelAnimationFrame(this.frame);
        window.removeEventListener('keydown', this.key);
        window.removeEventListener('beforeunload', this.warn);
        window.removeEventListener('copy', this.copying);
        window.removeEventListener('paste', this.pasted);
        document.fonts.removeEventListener('loadingdone', this.arrived);
    }

    // Side panels

    panel({ params }: Params<{ name: string }>): void {
        for (const tab of this.tabTargets) {
            tab.setAttribute('aria-selected', String(tab.dataset.designerNameParam === params.name));
        }

        for (const panel of this.panelTargets) {
            panel.hidden = panel.dataset.name !== params.name;
        }
    }

    // Adding

    addText({ params }: Params<{ size: number; bold: boolean; label: string }>): void {
        this.add({ type: 'text', w: 120, h: Math.max(7, params.size * 0.5), text: params.label, font: 'freesans', size: params.size, bold: params.bold, italic: false, align: 'center', colour: this.mainColour(), spacing: 0, leading: 1.3 });
    }

    addShape({ params }: Params<{ kind: string }>): void {
        const colour = this.mainColour();
        const look = { type: 'shape' as const, shape: 'rect' as const, fill: colour, stroke: '', thickness: 0.8, radius: 0, opacity: 1, w: 70, h: 35 };
        const kinds: Record<string, Partial<Part>> = {
            round: { radius: 6 },
            ellipse: { w: 45, h: 45, shape: 'ellipse' },
            line: { w: 120, h: 0.6 },
            frame: { x: 5, y: 5, w: 200, h: 287, fill: '', stroke: colour },
        };
        this.add({ ...look, ...kinds[params.kind] });
    }

    /** Puts back a part that was there from the start. */
    addOriginal({ params }: Params<{ kind: string }>): void {
        const part = this.config.original.elements.find((candidate) => params.kind === (candidate.block ?? ('image' === candidate.type ? candidate.src : candidate.type)));

        if (part) {
            this.add({ ...part, group: '', locked: false });
        }
    }

    addFact({ params }: Params<{ name: string }>): void {
        const fact = `{{${params.name}}}`;
        const [part] = this.selection();

        if (this.typing) {
            this.typing.setRangeText(fact, this.typing.selectionStart, this.typing.selectionEnd, 'end');
            this.typing.dispatchEvent(new Event('input'));
        } else if ('text' === part?.type && 1 === this.chosen.size && !part.locked) {
            part.text = `${part.text} ${fact}`;
            this.commit(true);
        } else {
            this.add({ type: 'text', w: 90, h: 7, text: fact, font: 'freesans', size: 12, bold: false, italic: false, align: 'left', colour: this.mainColour(), spacing: 0, leading: 1.3 });
        }
    }

    /** Clicking a button would otherwise end the typing it is meant for. */
    hold(event: Event): void {
        event.preventDefault();
    }

    async upload(event: Event): Promise<void> {
        const input = event.target as HTMLInputElement;
        const [file] = input.files ?? [];
        const use = input.dataset.use;

        if (!file) {
            return;
        }

        await this.use(file, use);
        input.value = '';
    }

    /** A picture that is dropped on the page. */
    drop(event: DragEvent): void {
        event.preventDefault();
        this.sheet.classList.toggle('over', 'dragover' === event.type);
        const file = 'drop' === event.type ? event.dataTransfer?.files[0] : undefined;

        if (file) {
            void this.use(file);
        }
    }

    private async use(file: File, use?: string): Promise<void> {
        this.say('');

        try {
            const { name, w, h } = await this.store(file);
            const [part] = this.selection();

            if ('background' === use) {
                this.page.background.image = name;
                this.commit();
            } else if ('replace' === use && 'image' === part?.type) {
                Object.assign(part, { src: name, h: round((part.w * h) / w) });
                this.commit();
            } else {
                const width = Math.min(80, (80 * w) / h);
                this.add({ type: 'image', w: width, h: (width * h) / w, src: name, opacity: 1 });
            }

            this.listPictures();
        } catch {
            this.say(this.config.labels.picture);
        }
    }

    // Background

    background(): void {
        this.page.background.colour = this.colourTarget.value;
        this.page.background.opacity = Number(this.opacityTarget.value) / 100;
        this.commit();
    }

    swatch({ params }: Params<{ colour: string }>): void {
        this.page.background.colour = params.colour;
        this.commit();
    }

    clearBackground(): void {
        this.page.background.image = '';
        this.commit();
    }

    asBackground(): void {
        const [part] = this.selection();

        if ('image' === part?.type && part.src) {
            if ('logo' === part.src) {
                this.filling.images.logo2 = this.filling.logo;
            }

            Object.assign(this.page.background, { image: 'logo' === part.src ? 'logo2' : part.src, opacity: 1 });
            this.remove();
        }
    }

    // Changing what is selected

    set(event: Event): void {
        const input = event.target as HTMLInputElement | HTMLSelectElement;
        const name = input.dataset.prop as keyof Part;

        for (const part of this.selection()) {
            if (part.locked || undefined === part[name]) {
                continue;
            }

            const number = 'opacity' === name ? Number(input.value) / 100 : Number(input.value);
            const value = 'number' === input.type || 'range' === input.type ? number : input.value;

            if ('' === input.value || (Number.isNaN(number) && 'number' === typeof value)) {
                continue;
            }

            if ('w' === name && ('image' === part.type || 'qr' === part.type)) {
                part.h = round((part.h * Number(value)) / part.w);
            }

            Object.assign(part, { [name]: value });
        }

        // Dragging a slider is one change, not a hundred.
        const now = Date.now();

        if (this.last.name === name && now - this.last.at < 800 && this.past.length > 1) {
            this.past.pop();
        }

        this.last = { name, at: now };
        this.commit(true);
    }

    toggle({ params }: Params<{ prop: 'bold' | 'italic' }>): void {
        const parts = this.selection().filter((part) => 'text' === part.type && !part.locked);
        const on = !parts.every((part) => part[params.prop]);
        parts.forEach((part) => (part[params.prop] = on));
        this.commit(true);
    }

    none({ params }: Params<{ prop: 'fill' | 'stroke' }>): void {
        this.selection().filter((part) => 'shape' === part.type && !part.locked).forEach((part) => (part[params.prop] = ''));
        this.commit();
    }

    alignTo(event: Event): void {
        const select = event.target as HTMLSelectElement;
        const to = select.value;
        select.value = '';
        const parts = this.selection().filter((part) => !part.locked);
        const box = this.around(parts);
        const move = ({ left: [-box.x, 0], center: [(PAGE.w - box.w) / 2 - box.x, 0], right: [PAGE.w - box.w - box.x, 0], top: [0, -box.y], middle: [0, (PAGE.h - box.h) / 2 - box.y], bottom: [0, PAGE.h - box.h - box.y] } as Record<string, number[]>)[to] ?? [0, 0];
        parts.forEach((part) => Object.assign(part, { x: round(part.x + move[0]), y: round(part.y + move[1]) }));
        this.commit();
    }

    order({ params }: Params<{ step: number }>): void {
        const parts = this.page.elements;
        const moving = params.step > 0 ? [...parts].reverse() : [...parts];

        for (const part of moving.filter((candidate) => this.chosen.has(candidate.id))) {
            const from = parts.indexOf(part);
            const to = from + Math.sign(params.step);

            if (Math.abs(params.step) > 1) {
                parts.splice(from, 1);
                parts.splice(params.step > 0 ? parts.length : 0, 0, part);
            } else if (parts[to] && !this.chosen.has(parts[to].id)) {
                [parts[from], parts[to]] = [parts[to], parts[from]];
            }
        }

        this.commit();
    }

    lock(): void {
        const on = !this.selection().every((part) => part.locked);
        this.selection().forEach((part) => (part.locked = on));
        this.commit();
    }

    group(): void {
        const parts = this.selection();
        const together = '' !== parts[0]?.group && parts.every((part) => part.group === parts[0].group);
        const name = together ? '' : fresh();
        parts.forEach((part) => (part.group = name));
        this.commit();
    }

    /** Turns a ready-made part into the words and boxes it is made of, so that each can be changed. */
    apart(): void {
        const chosen = this.selection().filter((part) => 'block' === part.type && 'part_payment' !== part.block && !part.locked);
        this.chosen.clear();

        for (const part of chosen) {
            const pieces = takeApart({ ...part, turn: 0 }, this.sheet, this.filling, this.config.apart, PX * this.scale).map((piece) => ({
                ...piece, id: fresh(), locked: false, group: '', turn: 0, x: round(piece.x ?? 0), y: round(piece.y ?? 0), w: round(piece.w ?? 1), h: round(piece.h ?? 1),
            }) as Part);
            this.page.elements.splice(this.page.elements.indexOf(part), 1, ...pieces);
            pieces.forEach(({ id }) => this.chosen.add(id));
        }

        this.commit();
    }

    /** A click beside the page. */
    leave(event: Event): void {
        if (event.target === this.stageTarget) {
            this.stopTyping();
            this.select(undefined);
        }
    }

    duplicate(): void {
        this.copy();
        this.paste();
    }

    remove(): void {
        this.page.elements = this.page.elements.filter((part) => !this.chosen.has(part.id) || part.locked);
        this.chosen.clear();
        this.commit();
    }

    startOver(): void {
        const { images, ...page } = structuredClone(this.config.original);
        Object.assign(this.filling.images, images);
        this.page = page;
        this.chosen.clear();
        this.commit();
    }

    clearPage(): void {
        this.page.elements = [];
        this.chosen.clear();
        this.commit();
    }

    undo(): void {
        if (this.past.length > 1) {
            this.future.push(this.past.pop() as string);
            this.restore();
        }
    }

    redo(): void {
        const next = this.future.pop();

        if (next) {
            this.past.push(next);
            this.restore();
        }
    }

    // The office, and saving

    office(event: Event): void {
        const input = event.target as HTMLInputElement;
        const facts = this.filling.facts;
        facts[input.dataset.placeholder ?? ''] = input.value;
        facts.office_address_line = facts.office_address.replace(/\n/g, ', ');
        this.unsavedValue = true;
        this.render();
    }

    submit(event: SubmitEvent): void {
        this.stopTyping();
        const used = new Set([this.page.background.image, ...this.page.elements.map((part) => part.src)]);
        const images = Object.fromEntries(Object.entries(this.filling.images).filter(([name]) => used.has(name)));
        this.designTarget.value = JSON.stringify({ ...this.page, images });

        // The sample opens in its own tab, so this page keeps what is not saved yet.
        if (!event.submitter?.hasAttribute('formtarget')) {
            this.unsavedValue = false;
        }
    }

    // Zoom

    zoom({ params }: Params<{ by: number }>): void {
        this.fitted = 0 === params.by;

        if (this.fitted) {
            this.fit();
        } else {
            this.resize(this.scale * (params.by > 0 ? 1.2 : 1 / 1.2));
        }
    }

    /** The whole page, unless that makes it too small to read. */
    private fit(): void {
        const { clientWidth, clientHeight } = this.stageTarget;
        const wide = (clientWidth - (clientWidth < 600 ? 24 : 48)) / (PAGE.w * PX);
        this.resize(Math.min(wide, Math.max(0.75, (clientHeight - 48) / (PAGE.h * PX))));
    }

    private resize(scale: number): void {
        this.scale = Math.min(4, Math.max(0.2, scale));
        this.sheet.style.setProperty('--zoom', String(this.scale));
        Object.assign(this.sheet.style, { transform: `scale(${this.scale})`, transformOrigin: '0 0' });
        Object.assign(this.hostTarget.style, { width: `${PAGE.w * PX * this.scale}px`, height: `${PAGE.h * PX * this.scale}px` });
        this.showQuick();
        this.zoomTarget.textContent = `${Math.round(this.scale * 100)}%`;
    }

    // Drawing

    private render(): void {
        this.nodes.clear();
        const paper = document.createElement('div');
        const { colour, image, opacity } = this.page.background;
        paper.className = 'paper';
        paper.style.backgroundColor = colour;

        if ('' !== image && this.filling.images[image]) {
            const picture = document.createElement('img');
            Object.assign(picture, { src: this.filling.images[image], alt: '', draggable: false });
            picture.style.opacity = String(opacity);
            paper.append(picture);
        }

        const parts = this.page.elements.map((part) => {
            const node = draw(part, this.filling);
            node.classList.toggle('locked', part.locked);
            this.nodes.set(part.id, node);

            return node;
        });

        this.sheet.replaceChildren(paper, ...parts, ...(this.typing ? [this.typing] : []));
        this.page.elements.forEach((part) => this.measure(part));
        this.frameSelection();
        this.listLayers();
        this.showTools();
        this.colourTarget.value = colour;
        this.opacityTarget.value = String(Math.round(opacity * 100));
        this.undoTarget.disabled = this.past.length < 2;
        this.redoTarget.disabled = 0 === this.future.length;
    }

    private measure(part: Part): void {
        const node = this.nodes.get(part.id);

        if (node && ('text' === part.type || 'block' === part.type)) {
            this.needed.set(part.id, shrink(node, part));
        }
    }

    private redraw(part: Part): void {
        const node = draw(part, this.filling);
        this.nodes.get(part.id)?.replaceWith(node);
        this.nodes.set(part.id, node);
        this.measure(part);
    }

    /** Keeps a change. Text that was changed gets the room it needs, instead of being made smaller. */
    private commit(grow = false): void {
        if (grow) {
            this.makeRoom();
        }

        const now = this.snapshot();

        if (now !== this.past[this.past.length - 1]) {
            this.past = [...this.past.slice(-99), now];
            this.future = [];
            this.unsavedValue = true;
        }

        this.render();
    }

    private makeRoom(): void {
        for (const part of this.selection()) {
            if ('text' === part.type) {
                this.redraw(part);
                part.h = round(Math.max(part.h, (this.needed.get(part.id) ?? 0) + 0.1));
            }
        }
    }

    private snapshot(): string {
        return JSON.stringify(this.page);
    }

    private restore(): void {
        this.page = JSON.parse(this.past[this.past.length - 1]) as Page;
        this.chosen = new Set(this.selection().map((part) => part.id));
        this.unsavedValue = true;
        this.render();
    }

    private add(part: Partial<Part> & Pick<Part, 'type' | 'w' | 'h'>): void {
        this.stopTyping();
        const middle = { x: (PAGE.w - part.w) / 2, y: this.inView() - part.h / 2 };
        const added = { locked: false, group: '', turn: 0, ...middle, ...part, id: fresh() } as Part;
        Object.assign(added, { x: round(added.x), y: round(added.y), w: round(added.w), h: round(added.h) });
        this.page.elements.push(added);
        this.chosen = new Set([added.id]);
        this.commit(true);
    }

    /** The middle of what can be seen of the page, so that what is added turns up in sight. */
    private inView(): number {
        const { top, height } = this.hostTarget.getBoundingClientRect();
        const stage = this.stageTarget.getBoundingClientRect();
        const from = Math.max(top, stage.top, 0);
        const to = Math.min(top + height, stage.bottom, window.innerHeight);

        return Math.min(PAGE.h - 20, Math.max(20, ((from + to) / 2 - top) / (PX * this.scale)));
    }

    private selection(): Part[] {
        return this.page.elements.filter((part) => this.chosen.has(part.id));
    }

    private select(part: Part | undefined, more = false, alone = false): void {
        const parts = part ? this.page.elements.filter((other) => other === part || (!alone && '' !== part.group && other.group === part.group)) : [];
        const off = more && part && this.chosen.has(part.id);

        if (!more) {
            this.chosen.clear();
        }

        parts.forEach(({ id }) => (off ? this.chosen.delete(id) : this.chosen.add(id)));
        this.frameSelection();
        this.listLayers();
        this.showTools();
    }

    private around(all: Part[]): Box {
        const parts = all.map(bounds);
        const x = Math.min(...parts.map((part) => part.x));
        const y = Math.min(...parts.map((part) => part.y));

        return { x, y, w: Math.max(...parts.map((part) => part.x + part.w)) - x, h: Math.max(...parts.map((part) => part.y + part.h)) - y };
    }

    private frameSelection(): void {
        this.sheet.querySelectorAll('.box').forEach((box) => box.remove());
        const parts = this.selection();

        for (const part of parts) {
            const box = document.createElement('div');
            box.className = part.locked ? 'box locked' : 'box';
            place(box, part);

            if (1 === parts.length && !part.locked) {
                const corners = ['nw', 'ne', 'sw', 'se'];
                const handles = 'qr' === part.type ? corners : 'text' === part.type ? [...corners, 'e', 'w', 's'] : [...corners, 'n', 'e', 's', 'w'];

                for (const side of handles) {
                    const handle = document.createElement('div');
                    handle.className = 'handle';
                    handle.dataset.side = side;
                    handle.style.left = side.includes('w') ? '0' : side.includes('e') ? '100%' : '50%';
                    handle.style.top = side.includes('n') ? '0' : side.includes('s') ? '100%' : '50%';
                    handle.style.cursor = `${side}-resize`;
                    box.append(handle);
                }

                const stem = document.createElement('div');
                const turn = document.createElement('div');
                stem.className = 'stem';
                turn.className = 'handle';
                turn.dataset.side = 'turn';
                Object.assign(turn.style, { left: '50%', top: `calc(-24px / var(--zoom))` });
                box.append(stem, turn);
            }

            this.sheet.append(box);
        }

        this.showQuick();
    }

    private listLayers(): void {
        const items = [...this.page.elements].reverse().map((part) => {
            const button = document.createElement('button');
            const kind = part.block ?? ('image' === part.type && 'logo' === part.src ? 'logo' : 'shape' === part.type ? part.shape ?? '' : part.type);
            button.type = 'button';
            button.className = 'designer-layer';
            button.textContent = 'text' === part.type ? (part.text ?? '').replace(/\n/g, ' ').slice(0, 60) || this.config.labels.text : this.config.labels[kind] ?? kind;
            button.setAttribute('aria-pressed', String(this.chosen.has(part.id)));
            button.addEventListener('click', (event) => {
                this.stopTyping();
                this.select(part, event.shiftKey, true);
                this.nodes.get(part.id)?.scrollIntoView({ block: 'nearest' });
            });

            return button;
        });

        this.layersTarget.replaceChildren(...items);
    }

    private listPictures(): void {
        const pictures = Object.entries(this.filling.images).map(([name, src]) => {
            const button = document.createElement('button');
            const image = document.createElement('img');
            button.type = 'button';
            button.className = 'designer-picture';
            button.setAttribute('aria-label', this.config.labels.use);
            Object.assign(image, { src, alt: '' });
            button.append(image);
            button.addEventListener('click', () => {
                const width = Math.min(80, (80 * image.naturalWidth) / image.naturalHeight);
                this.add({ type: 'image', w: width, h: (width * image.naturalHeight) / image.naturalWidth, src: name, opacity: 1 });
            });

            return button;
        });

        this.picturesTarget.replaceChildren(...pictures);
    }

    /** Shows the tools for what is selected, set to how it is now. */
    private showTools(): void {
        const parts = this.selection();
        const kinds = new Set(parts.map((part) => part.type));
        const locked = parts.length > 0 && parts.every((part) => part.locked);

        for (const tool of this.toolsTarget.querySelectorAll<HTMLElement>('[data-for]')) {
            const wanted = (tool.dataset.for ?? '').split(' ');
            tool.hidden = 'none' === wanted[0] ? parts.length > 0 : 0 === parts.length || (locked && !wanted.includes('lock')) || ('any' !== wanted[0] && 'lock' !== wanted[0] && ![...kinds].every((kind) => wanted.includes(kind)));
        }

        for (const input of this.toolsTarget.querySelectorAll<HTMLInputElement | HTMLSelectElement>('[data-prop]')) {
            const value = parts[0]?.[input.dataset.prop as keyof Part];

            if (undefined !== value && document.activeElement !== input) {
                input.value = 'opacity' === input.dataset.prop ? String(Math.round(Number(value) * 100)) : String(value || ('color' === input.type ? '#ffffff' : value));
            }
        }

        for (const button of this.element.querySelectorAll<HTMLElement>('[data-pressed]')) {
            const name = button.dataset.pressed as 'bold' | 'italic' | 'locked' | 'group';
            button.setAttribute('aria-pressed', String(parts.length > 0 && parts.every((part) => Boolean(part[name]))));
        }
    }

    private mainColour(): string {
        const [part] = this.selection();
        const own = part?.colour || part?.fill;

        return own || this.config.original.elements.find((candidate) => 'shape' === candidate.type && candidate.fill)?.fill || '#0d0d0d';
    }

    // Moving and resizing

    private readonly grab = (event: PointerEvent): void => {
        const target = event.target as HTMLElement;

        if (target === this.typing || 0 !== event.button) {
            return;
        }

        this.stopTyping();
        const side = target.closest<HTMLElement>('.handle')?.dataset.side;
        const id = target.closest<HTMLElement>('.part')?.dataset.id;
        const part = this.page.elements.find((candidate) => candidate.id === id);

        if (side) {
            event.preventDefault();

            if ('turn' === side) {
                this.spin();
            } else if (1 === side.length && 'image' === this.selection()[0].type) {
                this.crop(event, side);
            } else {
                this.stretch(event, side);
            }
        } else if (!part || event.shiftKey || !this.chosen.has(part.id)) {
            this.select(part, event.shiftKey);
        }

        if (!side && 'touch' !== event.pointerType && (!part || part.locked)) {
            event.preventDefault();
            (document.activeElement as HTMLElement | null)?.blur();
            this.lasso(event);
        }

        if (!side && part && !part.locked && this.chosen.has(part.id)) {
            event.preventDefault();
            (document.activeElement as HTMLElement | null)?.blur();
            this.drag(event);
        }
    };

    private follow(start: PointerEvent, move: (x: number, y: number, event: PointerEvent) => void, grow = false, done?: () => void): void {
        const perMm = PX * this.scale;
        let moved = false;
        const step = (event: PointerEvent): void => {
            const [x, y] = [event.clientX - start.clientX, event.clientY - start.clientY];

            // A click is seldom perfectly still.
            if (moved || Math.hypot(x, y) > 3) {
                moved = true;
                cancelAnimationFrame(this.frame);
                this.frame = requestAnimationFrame(() => move(x / perMm, y / perMm, event));
            }
        };
        const stop = (event: PointerEvent): void => {
            window.removeEventListener('pointermove', step);
            window.removeEventListener('pointerup', stop);
            window.removeEventListener('pointercancel', stop);
            cancelAnimationFrame(this.frame);

            if (moved) {
                move((event.clientX - start.clientX) / perMm, (event.clientY - start.clientY) / perMm, event);
                this.guides([], []);
                done?.();
                this.commit(grow);
            }
        };
        window.addEventListener('pointermove', step);
        window.addEventListener('pointerup', stop);
        window.addEventListener('pointercancel', stop);
    }

    private drag(start: PointerEvent): void {
        const parts = this.selection().filter((part) => !part.locked);
        const from = parts.map(({ x, y }) => ({ x, y }));
        const box = this.around(parts);
        const others = this.page.elements.filter((part) => !this.chosen.has(part.id));
        const stops = (at: 'x' | 'y', size: 'w' | 'h'): number[] => [0, PAGE[size] / 2, PAGE[size], ...others.map(bounds).flatMap((part) => [part[at], part[at] + part[size] / 2, part[at] + part[size]])];
        const [across, down] = [stops('x', 'w'), stops('y', 'h')];
        const snap = (at: number, size: number, lines: number[]): { by: number; line: number | null } => {
            let best = { by: 0, line: null as number | null, far: 5 / (PX * this.scale) };

            for (const edge of [at, at + size / 2, at + size]) {
                for (const line of lines) {
                    if (Math.abs(line - edge) < best.far) {
                        best = { by: line - edge, line, far: Math.abs(line - edge) };
                    }
                }
            }

            return best;
        };

        this.follow(start, (x, y, event) => {
            // Shift keeps it on a straight line, Alt turns off the snapping.
            if (event.shiftKey) {
                [x, y] = Math.abs(x) > Math.abs(y) ? [x, 0] : [0, y];
            }

            const [h, v] = event.altKey ? [{ by: 0, line: null }, { by: 0, line: null }] : [snap(box.x + x, box.w, across), snap(box.y + y, box.h, down)];
            parts.forEach((part, index) => {
                Object.assign(part, { x: round(from[index].x + x + h.by), y: round(from[index].y + y + v.by) });
                Object.assign(this.nodes.get(part.id)?.style ?? {}, { left: `${part.x}mm`, top: `${part.y}mm` });
            });
            this.guides([h.line], [v.line]);
            this.frameSelection();
        });
    }

    private stretch(start: PointerEvent, side: string): void {
        const [part] = this.selection();
        const from = { ...part };
        const corner = 2 === side.length;
        const whole = corner && 'shape' !== part.type && 'block' !== part.type;

        this.follow(start, (right, down, event) => {
            const [x, y] = this.along(part, right, down);
            let w = Math.max(1, from.w + (side.includes('e') ? x : side.includes('w') ? -x : 0));
            let h = Math.max(0.3, from.h + (side.includes('s') ? y : side.includes('n') ? -y : 0));

            // Pictures keep their shape, and text gets bigger with its box.
            if (whole || (corner && event.shiftKey)) {
                const share = Math.max(w / from.w, h / from.h);
                [w, h] = [from.w * share, from.h * share];

                if ('text' === part.type) {
                    part.size = Math.max(4, Math.round((from.size ?? 11) * share * 2) / 2);
                }
            }

            this.anchor(part, from, side, w, h);
            this.redraw(part);
            this.frameSelection();
        }, 's' !== side);
    }

    /** A movement of the pointer, seen from a part that may be turned. */
    private along(part: Part, x: number, y: number): [number, number] {
        const angle = (part.turn * Math.PI) / 180;

        return [x * Math.cos(angle) + y * Math.sin(angle), y * Math.cos(angle) - x * Math.sin(angle)];
    }

    /** Gives a part another size, while the side opposite to the one that is pulled stays where it is. */
    private anchor(part: Part, from: Part, side: string, w: number, h: number): void {
        const angle = (part.turn * Math.PI) / 180;
        const x = ((w - from.w) / 2) * (side.includes('w') ? -1 : side.includes('e') ? 1 : 0);
        const y = ((h - from.h) / 2) * (side.includes('n') ? -1 : side.includes('s') ? 1 : 0);
        Object.assign(part, {
            w: round(w),
            h: round(h),
            x: round(from.x + from.w / 2 + x * Math.cos(angle) - y * Math.sin(angle) - w / 2),
            y: round(from.y + from.h / 2 + x * Math.sin(angle) + y * Math.cos(angle) - h / 2),
        });
    }

    private spin(): void {
        const [part] = this.selection();
        const page = this.sheet.getBoundingClientRect();
        const perMm = PX * this.scale;
        const middle = { x: page.left + (part.x + part.w / 2) * perMm, y: page.top + (part.y + part.h / 2) * perMm };
        const turn = (event: PointerEvent): void => {
            const angle = (Math.atan2(event.clientY - middle.y, event.clientX - middle.x) * 180) / Math.PI + 90;
            // It catches on the straight angles, and with Shift on every 15 degrees.
            const near = Math.round(angle / (event.shiftKey ? 15 : 45)) * (event.shiftKey ? 15 : 45);
            const to = event.shiftKey || Math.abs(angle - near) < 4 ? near : Math.round(angle);
            part.turn = to > 180 ? to - 360 : to;
            place(this.nodes.get(part.id) as HTMLElement, part);
            this.frameSelection();
        };
        const stop = (): void => {
            window.removeEventListener('pointermove', turn);
            this.commit();
        };
        window.addEventListener('pointermove', turn);
        window.addEventListener('pointerup', stop, { once: true });
    }

    /** Pulling a side of a picture inwards cuts that side off. */
    private crop(start: PointerEvent, side: string): void {
        const [part] = this.selection();
        const from = { ...part };
        const src = 'logo' === part.src ? this.filling.logo : this.filling.images[part.src ?? ''] ?? this.filling.signatures?.[part.src ?? ''] ?? '';
        const image = new Image();
        image.src = src;

        this.follow(start, (right, down) => {
            const [x, y] = this.along(part, right, down);
            const w = Math.min(from.w, Math.max(2, from.w + ('e' === side ? x : 'w' === side ? -x : 0)));
            const h = Math.min(from.h, Math.max(2, from.h + ('s' === side ? y : 'n' === side ? -y : 0)));
            this.anchor(part, from, side, w, h);
            const node = this.nodes.get(part.id) as HTMLElement;
            place(node, part);
            node.style.overflow = 'hidden';
            Object.assign((node.firstElementChild as HTMLElement).style, { width: `${from.w}mm`, height: `${from.h}mm`, marginLeft: `${'w' === side ? w - from.w : 0}mm`, marginTop: `${'n' === side ? h - from.h : 0}mm` });
            this.frameSelection();
        }, false, () => {
            const canvas = document.createElement('canvas');
            const [w, h] = [part.w / from.w, part.h / from.h];
            [canvas.width, canvas.height] = [Math.max(1, Math.round(image.naturalWidth * w)), Math.max(1, Math.round(image.naturalHeight * h))];
            canvas.getContext('2d')?.drawImage(image, 'w' === side ? canvas.width - image.naturalWidth : 0, 'n' === side ? canvas.height - image.naturalHeight : 0);
            part.src = fresh();
            this.filling.images[part.src] = src.startsWith('data:image/jpeg') ? canvas.toDataURL('image/jpeg', 0.92) : canvas.toDataURL('image/png');
        });
    }

    /** Drawing a box over the page selects what it touches. */
    private lasso(start: PointerEvent): void {
        const page = this.sheet.getBoundingClientRect();
        const perMm = PX * this.scale;
        const [x, y] = [(start.clientX - page.left) / perMm, (start.clientY - page.top) / perMm];
        const box = document.createElement('div');
        box.className = 'marquee';

        this.follow(start, (right, down) => {
            const area = { x: Math.min(x, x + right), y: Math.min(y, y + down), w: Math.abs(right), h: Math.abs(down) };
            const touched = this.page.elements.filter((part) => {
                const at = bounds(part);

                return !part.locked && at.x < area.x + area.w && at.x + at.w > area.x && at.y < area.y + area.h && at.y + at.h > area.y;
            });
            const groups = new Set(touched.map((part) => part.group).filter((group) => '' !== group));
            this.chosen = new Set(this.page.elements.filter((part) => touched.includes(part) || groups.has(part.group)).map((part) => part.id));
            this.frameSelection();
            place(box, area);
            this.sheet.append(box);
        });
    }

    /** The tools that stay next to what is selected. */
    private readonly showQuick = (): void => {
        const parts = this.selection();
        const quick = this.quickTarget;
        quick.hidden = 0 === parts.length || null !== this.typing;

        if (!quick.hidden) {
            const page = this.sheet.getBoundingClientRect();
            const stage = this.stageTarget.getBoundingClientRect();
            const box = this.around(parts);
            const perMm = PX * this.scale;
            const [left, top] = [page.left + (box.x + box.w / 2) * perMm - quick.offsetWidth / 2, page.top + (box.y + box.h) * perMm + 14];
            quick.style.left = `${Math.max(stage.left + 8, Math.min(stage.right - quick.offsetWidth - 8, left))}px`;
            quick.style.top = `${Math.max(stage.top + 8, Math.min(stage.bottom - quick.offsetHeight - 8, top))}px`;
        }
    };

    private guides(x: (number | null)[], y: (number | null)[]): void {
        this.sheet.querySelectorAll('.guide').forEach((guide) => guide.remove());

        for (const [kind, property, lines] of [['x', 'left', x], ['y', 'top', y]] as const) {
            for (const line of lines) {
                if (null !== line) {
                    const guide = document.createElement('div');
                    guide.className = `guide ${kind}`;
                    guide.style[property] = `${line}mm`;
                    this.sheet.append(guide);
                }
            }
        }
    }

    // Typing on the page

    private readonly open = (event: Event): void => {
        const id = (event.target as HTMLElement).closest<HTMLElement>('.part')?.dataset.id;
        const part = this.page.elements.find((candidate) => candidate.id === id);

        if (part && !part.locked) {
            this.select(part, false, true);

            if ('text' === part.type) {
                this.type(part);
            }
        }
    };

    write(): void {
        const [part] = this.selection();

        if ('text' === part?.type) {
            this.type(part);
        }
    }

    private type(part: Part): void {
        const area = document.createElement('textarea');
        const node = (): HTMLElement | undefined => this.nodes.get(part.id);
        area.value = part.text ?? '';
        area.maxLength = 3000;
        area.style.cssText = `${typeStyle(part)}left:${part.x}mm;top:${part.y}mm;width:${part.w}mm;transform:rotate(${part.turn}deg);`;
        area.setAttribute('aria-label', this.config.labels.text);
        this.typing = area;
        node()?.classList.add('typing');
        this.sheet.append(area);
        const room = (): void => {
            area.style.height = '0';
            area.style.height = `${Math.max(area.scrollHeight, part.h * PX)}px`;
        };
        area.addEventListener('input', () => {
            part.text = area.value;
            room();
        });
        area.addEventListener('blur', () => this.stopTyping());
        room();
        area.focus();
        area.select();
        this.showQuick();
    }

    private stopTyping(): void {
        const area = this.typing;

        if (area) {
            this.typing = null;
            area.remove();
            this.commit(true);
        }
    }

    private readonly key = (event: KeyboardEvent): void => {
        const at = event.composedPath()[0];

        if (at instanceof HTMLTextAreaElement && at === this.typing) {
            if ('Escape' === event.key) {
                this.stopTyping();
            }

            return;
        }

        if (at instanceof HTMLInputElement || at instanceof HTMLTextAreaElement || at instanceof HTMLSelectElement) {
            return;
        }

        const command = event.ctrlKey || event.metaKey;
        const far = event.shiftKey ? 5 : 0.5;
        const arrow = ({ ArrowLeft: [-far, 0], ArrowRight: [far, 0], ArrowUp: [0, -far], ArrowDown: [0, far] } as Record<string, number[]>)[event.key];
        const shortcut = ({ z: () => (event.shiftKey ? this.redo() : this.undo()), y: () => this.redo(), d: () => this.duplicate(), g: () => this.group(), a: () => this.selectAll() } as Record<string, () => void>)[event.key.toLowerCase()];

        if (command && shortcut) {
            shortcut();
        } else if (!command && this.chosen.size > 0 && ('Delete' === event.key || 'Backspace' === event.key)) {
            this.remove();
        } else if (!command && this.chosen.size > 0 && arrow) {
            this.selection().filter((part) => !part.locked).forEach((part) => Object.assign(part, { x: round(part.x + arrow[0]), y: round(part.y + arrow[1]) }));
            this.commit();
        } else if ('Escape' === event.key) {
            this.select(undefined);
        } else {
            return;
        }

        event.preventDefault();
    };

    private selectAll(): void {
        this.chosen = new Set(this.page.elements.map((part) => part.id));
        this.select(undefined, true);
    }

    private copy(): void {
        this.copied = structuredClone(this.selection());
    }

    private paste(): void {
        const groups = new Map<string, string>();
        const parts = this.copied.map((part) => {
            if ('' !== part.group && !groups.has(part.group)) {
                groups.set(part.group, fresh());
            }

            return { ...part, id: fresh(), group: groups.get(part.group) ?? '', locked: false, x: part.x + 4, y: part.y + 4 };
        });

        if (parts.length > 0) {
            this.page.elements.push(...parts);
            this.chosen = new Set(parts.map((part) => part.id));
            this.copied = structuredClone(parts);
            this.commit();
        }
    }

    // Pictures

    /** Photos from a phone are far larger than print needs. */
    private async store(file: File): Promise<{ name: string; w: number; h: number }> {
        const image = await createImageBitmap(file);
        const share = Math.min(1, 1800 / Math.max(image.width, image.height));
        const canvas = document.createElement('canvas');
        [canvas.width, canvas.height] = [Math.round(image.width * share), Math.round(image.height * share)];
        canvas.getContext('2d')?.drawImage(image, 0, 0, canvas.width, canvas.height);
        const name = fresh();
        this.filling.images[name] = canvas.toDataURL('image/jpeg' === file.type ? 'image/jpeg' : 'image/png', 0.88);

        return { name, w: canvas.width, h: canvas.height };
    }

    private say(problem: string): void {
        this.problemTarget.textContent = problem;
        this.problemTarget.hidden = '' === problem;
    }

    private readonly arrived = (): void => {
        if (!this.typing) {
            this.render();
        }
    };

    private readonly copying = (event: ClipboardEvent): void => {
        const at = event.composedPath()[0];

        if (this.chosen.size > 0 && !(at instanceof HTMLInputElement || at instanceof HTMLTextAreaElement)) {
            this.copy();
            // Replaces a picture that was copied before, or that would be pasted instead.
            event.clipboardData?.setData('text/plain', this.copied.map((part) => part.text ?? '').join('\n'));
            event.preventDefault();
        }
    };

    private readonly pasted = (event: ClipboardEvent): void => {
        const file = [...(event.clipboardData?.files ?? [])].find((candidate) => candidate.type.startsWith('image/'));

        if (file) {
            event.preventDefault();
            void this.use(file);
        } else if (!(event.composedPath()[0] instanceof HTMLInputElement || event.composedPath()[0] instanceof HTMLTextAreaElement)) {
            this.paste();
        }
    };

    private readonly warn = (event: BeforeUnloadEvent): void => {
        if (this.unsavedValue) {
            event.preventDefault();
        }
    };
}
