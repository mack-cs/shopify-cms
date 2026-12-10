{{-- Storefront product media uses a 4:5 frame with centered cover. Full view and the lightbox keep the original proportions. --}}
<div
    class="api-lifestyle-preview"
    x-data="{
        full: false,
        open: false,
        scale: 1,
        originX: 0,
        originY: 0,
        dragging: false,
        lastX: 0,
        lastY: 0,
        openPreview() {
            this.open = true;
            this.scale = 1;
            this.originX = 0;
            this.originY = 0;
            this.dragging = false;
        },
        closePreview() {
            this.open = false;
            this.dragging = false;
        },
        zoomBy(delta) {
            this.scale = Math.min(6, Math.max(1, Math.round((this.scale + delta) * 100) / 100));
            if (this.scale <= 1) {
                this.scale = 1;
                this.originX = 0;
                this.originY = 0;
            }
        },
        startDrag(event) {
            if (this.scale <= 1) {
                return;
            }
            this.dragging = true;
            this.lastX = event.clientX;
            this.lastY = event.clientY;
        },
        moveDrag(event) {
            if (!this.dragging) {
                return;
            }
            this.originX += event.clientX - this.lastX;
            this.originY += event.clientY - this.lastY;
            this.lastX = event.clientX;
            this.lastY = event.clientY;
        },
        endDrag() {
            this.dragging = false;
        }
    }"
    x-init="
        const root = $el;
        const stopEscape = (event) => {
            if (!root.isConnected) {
                window.removeEventListener('keydown', stopEscape, true);
                return;
            }
            if (!open || event.key !== 'Escape') {
                return;
            }
            event.preventDefault();
            event.stopImmediatePropagation();
            closePreview();
        };
        window.addEventListener('keydown', stopEscape, true);
        return () => window.removeEventListener('keydown', stopEscape, true);
    "
>
    <style>
        .api-lifestyle-preview { display: grid; grid-template-columns: minmax(0, 1.15fr) minmax(16rem, 0.85fr); gap: 1.5rem; align-items: start; }
        .api-lifestyle-preview__stage { min-width: 0; }
        .api-lifestyle-preview__frame { display: flex; align-items: center; justify-content: center; width: min(100%, calc(68vh * 0.8)); max-width: 100%; aspect-ratio: 4 / 5; margin-inline: auto; padding: 0; overflow: hidden; border: 1px solid #e7e5e4; border-radius: 2px; background: #fff; cursor: zoom-in; }
        .api-lifestyle-preview__frame img { width: 100%; height: 100%; object-fit: cover; object-position: center center; }
        .api-lifestyle-preview__stage.is-full .api-lifestyle-preview__frame img { object-fit: contain; }
        .api-lifestyle-preview [x-cloak], .api-lifestyle-preview__lightbox[x-cloak] { display: none !important; }
        .api-lifestyle-preview__tools { display: flex; flex-wrap: wrap; gap: 0.5rem; align-items: center; margin-top: 0.75rem; }
        .api-lifestyle-preview__tools button, .api-lifestyle-preview__lightbox-bar button { appearance: none; border: 1px solid #d6d3d1; border-radius: 0.375rem; background: #fff; color: #1c1917; font: inherit; font-size: 0.875rem; line-height: 1.25rem; padding: 0.4rem 0.7rem; cursor: pointer; }
        .api-lifestyle-preview__hint { margin: 0.5rem 0 0; color: #57534e; font-size: 0.8125rem; line-height: 1.4; }
        .api-lifestyle-preview__missing { display: flex; align-items: center; justify-content: center; width: min(100%, calc(68vh * 0.8)); aspect-ratio: 4 / 5; margin-inline: auto; border: 1px solid #e7e5e4; background: #fafaf9; color: #57534e; text-align: center; padding: 1rem; }
        .api-lifestyle-preview__details { display: grid; gap: 0.85rem; margin: 0; }
        .api-lifestyle-preview__details div { display: grid; gap: 0.15rem; }
        .api-lifestyle-preview__details dt { color: #78716c; font-size: 0.75rem; font-weight: 600; letter-spacing: 0.04em; text-transform: uppercase; }
        .api-lifestyle-preview__details dd { margin: 0; color: #1c1917; font-size: 0.95rem; line-height: 1.45; white-space: pre-wrap; overflow-wrap: anywhere; }
        .api-lifestyle-preview__lightbox { position: fixed; inset: 0; z-index: 9999; display: flex; flex-direction: column; background: rgba(28, 25, 23, 0.92); }
        .api-lifestyle-preview__lightbox-bar { display: flex; flex-wrap: wrap; gap: 0.5rem; align-items: center; justify-content: flex-end; padding: 0.75rem; }
        .api-lifestyle-preview__lightbox-bar span { margin-right: auto; color: #fafaf9; font-size: 0.875rem; }
        .api-lifestyle-preview__lightbox-stage { flex: 1; min-height: 0; display: flex; align-items: center; justify-content: center; overflow: hidden; touch-action: none; }
        .api-lifestyle-preview__lightbox-stage img { max-width: 92vw; max-height: 84vh; width: auto; height: auto; object-fit: contain; transform-origin: center center; user-select: none; -webkit-user-drag: none; }
        @media (max-width: 768px) {
            .api-lifestyle-preview { grid-template-columns: 1fr; }
            .api-lifestyle-preview__frame, .api-lifestyle-preview__missing { width: min(100%, calc(62vh * 0.8)); }
        }
    </style>

    <div class="api-lifestyle-preview__stage" x-bind:class="{ 'is-full': full }">
        @if ($imageUrl)
            <div
                class="api-lifestyle-preview__frame"
                role="button"
                tabindex="0"
                aria-label="Open full-screen preview"
                x-on:click="openPreview()"
                x-on:keydown.enter.prevent="openPreview()"
                x-on:keydown.space.prevent="openPreview()"
            >
                <img src="{{ $imageUrl }}" alt="{{ $altText }}">
            </div>
            <div class="api-lifestyle-preview__tools">
                <button type="button" x-on:click="full = !full" x-text="full ? 'Match storefront framing' : 'Show full image'">Show full image</button>
            </div>
            <p class="api-lifestyle-preview__hint">The framed preview matches the product gallery: a 4:5 window, centered, without stretching. Full image and full-screen zoom show the whole photograph. Neither one adds it to the gallery.</p>
        @else
            <div class="api-lifestyle-preview__missing">The submitted image is not available to preview.</div>
        @endif
    </div>

    <dl class="api-lifestyle-preview__details">
        <div>
            <dt>Agent</dt>
            <dd>{{ $agent }}</dd>
        </div>
        <div>
            <dt>Submission date</dt>
            <dd>{{ $submittedAt }}</dd>
        </div>
        <div>
            <dt>Requested position</dt>
            <dd>{{ $requestedPosition }}</dd>
        </div>
        <div>
            <dt>Actual insertion position</dt>
            <dd>{{ $insertionPosition }}</dd>
        </div>
        <div>
            <dt>Alt text</dt>
            <dd>{{ $altText }}</dd>
        </div>
    </dl>

    @if ($imageUrl)
        <template x-teleport="body">
            <div
                class="api-lifestyle-preview__lightbox"
                x-show="open"
                x-cloak
                x-on:click.self="closePreview()"
            >
                <div class="api-lifestyle-preview__lightbox-bar">
                    <span x-text="Math.round(scale * 100) + '%'"></span>
                    <button type="button" x-on:click="zoomBy(-0.5)">Zoom out</button>
                    <button type="button" x-on:click="zoomBy(0.5)">Zoom in</button>
                    <button type="button" x-on:click="scale = 1; originX = 0; originY = 0">Reset</button>
                    <button type="button" x-on:click="closePreview()">Close</button>
                </div>
                <div
                    class="api-lifestyle-preview__lightbox-stage"
                    x-on:wheel.prevent="zoomBy($event.deltaY < 0 ? 0.25 : -0.25)"
                    x-on:pointerdown="startDrag($event)"
                    x-on:pointermove.window="moveDrag($event)"
                    x-on:pointerup.window="endDrag()"
                    x-on:pointercancel.window="endDrag()"
                    x-on:dblclick.prevent="scale = scale > 1 ? 1 : 2; if (scale === 1) { originX = 0; originY = 0 }"
                >
                    <img
                        src="{{ $imageUrl }}"
                        alt="{{ $altText }}"
                        draggable="false"
                        x-bind:style="`transform: translate(${originX}px, ${originY}px) scale(${scale}); cursor: ${scale > 1 ? 'grab' : 'zoom-in'};`"
                    >
                </div>
            </div>
        </template>
    @endif
</div>
