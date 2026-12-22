/** The page stands apart from the application (in a shadow root), as the PDF knows nothing of its styles. */
export default `
:host { display: block; }

.page.over { outline: 4px dashed #b84600; outline-offset: -4px; }
.page { background: #ffffff; color: #111111; font: 10pt freesans, sans-serif; height: 297mm; overflow: hidden; position: relative; user-select: none; -webkit-user-select: none; width: 210mm; }
.paper, .part, .box, .guide { position: absolute; }
.paper { inset: 0; }
.paper img { height: 100%; width: 100%; }
.part { cursor: move; overflow-wrap: anywhere; touch-action: none; }
.part.locked { cursor: default; touch-action: auto; }
.part.typing > div { visibility: hidden; }
.part img, .part svg { display: block; }
.hollow { pointer-events: none; }
.grip { pointer-events: stroke; }
.whole, .whole svg { height: 100%; width: 100%; }
table { border-collapse: collapse; }
td { font-size: inherit; padding: 0; }
.part:not(.locked):hover { outline: calc(1.5px / var(--zoom)) solid #b84600; }
.box { box-sizing: border-box; outline: calc(2px / var(--zoom)) solid #b84600; pointer-events: none; }
.box.locked { outline-style: dashed; }
.handle { background: #ffffff; border: calc(2px / var(--zoom)) solid #b84600; border-radius: 50%; box-sizing: border-box; height: calc(14px / var(--zoom)); margin: calc(-7px / var(--zoom)); pointer-events: auto; position: absolute; touch-action: none; width: calc(14px / var(--zoom)); }

.stem { background: #b84600; height: calc(22px / var(--zoom)); left: 50%; position: absolute; top: calc(-22px / var(--zoom)); width: calc(1.5px / var(--zoom)); }
.handle[data-side=turn] { background: #b84600; cursor: grab; }
.marquee { background: rgb(184 70 0 / 10%); outline: calc(1px / var(--zoom)) solid #b84600; pointer-events: none; position: absolute; }
.guide { background: #d6249f; pointer-events: none; }
.guide.x { bottom: 0; top: 0; width: calc(1px / var(--zoom)); }
.guide.y { height: calc(1px / var(--zoom)); left: 0; right: 0; }
textarea { background: transparent; border: 0; box-sizing: border-box; margin: 0; outline: calc(2px / var(--zoom)) dashed #b84600; overflow: hidden; padding: 0; position: absolute; resize: none; user-select: text; -webkit-user-select: text; }
`;
