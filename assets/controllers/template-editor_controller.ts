import { Controller } from '@hotwired/stimulus';

/* stimulusFetch: 'lazy' */
export default class TemplateEditorController extends Controller<HTMLElement> {
    static targets = ['form', 'frame', 'note', 'page'];
    static values = { url: String };

    declare formTarget: HTMLFormElement;
    declare frameTarget: HTMLIFrameElement;
    declare noteTarget: HTMLElement;
    declare pageTarget: HTMLElement;
    declare urlValue: string;

    private note = '';
    private unsaved = false;
    private timer: number | undefined;
    private request: AbortController | null = null;
    private wording: HTMLTextAreaElement | null = null;
    private readonly resizes = new ResizeObserver(() => this.fit());

    connect(): void {
        this.note = this.noteTarget.textContent ?? '';
        this.wording = this.formTarget.querySelector('textarea[name$="[body]"], textarea[name$="[footer]"]');
        this.formTarget.addEventListener('focusin', this.remember);
        window.addEventListener('beforeunload', this.warn);
        this.resizes.observe(this.pageTarget);
    }

    disconnect(): void {
        window.clearTimeout(this.timer);
        this.request?.abort();
        this.resizes.disconnect();
        this.formTarget.removeEventListener('focusin', this.remember);
        window.removeEventListener('beforeunload', this.warn);
    }

    changed(): void {
        this.unsaved = true;
        window.clearTimeout(this.timer);
        this.timer = window.setTimeout(() => void this.refresh(), 250);
    }

    submit(event: SubmitEvent): void {
        // The sample opens in its own tab, so what was typed here is still not published.
        if (null === (event.submitter?.getAttribute('formtarget') ?? null)) {
            this.unsaved = false;
        }
    }

    insert(event: Event & { params: { name: string } }): void {
        if (null === this.wording) {
            return;
        }

        this.wording.setRangeText(`{{${event.params.name}}}`, this.wording.selectionStart, this.wording.selectionEnd, 'end');
        this.wording.focus();
        this.changed();
    }

    /** The page is drawn at its real size, and made smaller to fit next to the form. */
    fit(): void {
        const frame = this.frameTarget;
        const scale = this.pageTarget.clientWidth / frame.offsetWidth;

        frame.style.transform = `scale(${scale})`;
        this.pageTarget.style.height = `${frame.offsetHeight * scale}px`;
    }

    private async refresh(): Promise<void> {
        this.request?.abort();
        this.request = new AbortController();

        try {
            const response = await fetch(this.urlValue, { method: 'POST', body: new FormData(this.formTarget), signal: this.request.signal });

            if (!response.ok || response.redirected) {
                throw new Error(response.statusText);
            }

            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            // Replaced in place: loading the frame anew would make it blink at every letter.
            this.frameTarget.contentDocument?.documentElement.replaceWith(page.documentElement);
            this.noteTarget.textContent = this.note;
        } catch (error) {
            if (!(error instanceof DOMException && 'AbortError' === error.name)) {
                this.noteTarget.textContent = this.noteTarget.dataset.failed ?? '';
            }
        }
    }

    private readonly remember = (event: FocusEvent): void => {
        if (event.target instanceof HTMLTextAreaElement && /\[(body|footer)]$/.test(event.target.name)) {
            this.wording = event.target;
        }
    };

    private readonly warn = (event: BeforeUnloadEvent): void => {
        if (this.unsaved) {
            event.preventDefault();
        }
    };
}
