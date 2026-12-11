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
        .api-lifestyle-modal { width: fit-content !important; max-width: min(68.75rem, calc(100vw - 2rem)) !important; max-height: calc(100dvh - 2rem); overflow: auto; }
        .api-lifestyle-modal .fi-modal-header { padding-top: 1.25rem; padding-bottom: 0.75rem; }
        .api-lifestyle-modal .fi-modal-content { padding-top: 0.75rem; padding-bottom: 0.75rem; }
        .api-lifestyle-modal .fi-modal-footer { padding-top: 0.75rem; padding-bottom: 1rem; }
        .api-lifestyle-preview { display: grid; grid-template-columns: auto 24rem; column-gap: 1.5rem; align-items: start; }
        .api-lifestyle-preview__stage { min-width: 0; }
        .api-lifestyle-preview__compare { display: grid; grid-template-columns: 1fr 1fr; gap: 0.75rem; align-items: start; }
        .api-lifestyle-preview__label { margin: 0 0 0.35rem; color: #6b7280; font-size: 0.75rem; font-weight: 500; line-height: 1rem; text-align: center; }
        .api-lifestyle-preview__frame { display: flex; align-items: center; justify-content: center; width: min(38rem, calc((100dvh - 17rem) * 0.8)); max-width: 100%; aspect-ratio: 4 / 5; margin: 0; padding: 0; overflow: hidden; border: 1px solid #e5e7eb; border-radius: 0.5rem; background: #fff; cursor: zoom-in; }
        .api-lifestyle-preview__frame img { width: 100%; height: 100%; object-fit: cover; object-position: center center; }
        .api-lifestyle-preview__stage.is-full .api-lifestyle-preview__frame img { object-fit: contain; }
        .api-lifestyle-preview [x-cloak], .api-lifestyle-preview__lightbox[x-cloak] { display: none !important; }
        .api-lifestyle-preview__tools { display: flex; justify-content: center; margin-top: 0.5rem; }
        .api-lifestyle-preview__tools button, .api-lifestyle-preview__lightbox-bar button { appearance: none; border: 1px solid #d1d5db; border-radius: 0.5rem; background: #fff; color: #374151; font: inherit; font-size: 0.875rem; font-weight: 600; line-height: 1.25rem; padding: 0.375rem 0.75rem; cursor: pointer; box-shadow: 0 1px 2px rgba(0, 0, 0, 0.05); }
        .api-lifestyle-preview__missing { display: flex; align-items: center; justify-content: center; width: min(38rem, calc((100dvh - 17rem) * 0.8)); aspect-ratio: 4 / 5; margin: 0; border: 1px solid #e5e7eb; border-radius: 0.5rem; background: #f9fafb; color: #6b7280; text-align: center; padding: 1rem; }
        .api-lifestyle-preview__details { display: grid; gap: 0.5rem; margin: 0.15rem 0 0; }
        .api-lifestyle-preview__details > div { display: grid; gap: 0.05rem; }
        .api-lifestyle-preview__details > .api-lifestyle-preview__positions { display: grid; grid-template-columns: 1fr 1fr; gap: 0.75rem; }
        .api-lifestyle-preview__positions > div { display: grid; gap: 0.05rem; }
        .api-lifestyle-preview__details dt { color: #6b7280; font-size: 0.75rem; font-weight: 500; line-height: 1rem; }
        .api-lifestyle-preview__details dd { margin: 0; color: #111827; font-size: 0.875rem; line-height: 1.25rem; white-space: pre-wrap; overflow-wrap: anywhere; }
        .api-lifestyle-preview__lightbox { position: fixed; inset: 0; z-index: 9999; display: flex; flex-direction: column; background: rgba(28, 25, 23, 0.92); }
        .api-lifestyle-preview__lightbox-bar { display: flex; flex-wrap: wrap; gap: 0.5rem; align-items: center; justify-content: flex-end; padding: 0.75rem; }
        .api-lifestyle-preview__lightbox-bar span { margin-right: auto; color: #fafaf9; font-size: 0.875rem; }
        .api-lifestyle-preview__lightbox-stage { flex: 1; min-height: 0; display: flex; align-items: center; justify-content: center; overflow: hidden; touch-action: none; }
        .api-lifestyle-preview__lightbox-stage img { max-width: 92vw; max-height: 84vh; width: auto; height: auto; object-fit: contain; transform-origin: center center; user-select: none; -webkit-user-drag: none; }
        @media (max-width: 768px) {
            .api-lifestyle-modal { width: calc(100vw - 2rem) !important; }
            .api-lifestyle-preview { grid-template-columns: 1fr; row-gap: 0.75rem; }
            .api-lifestyle-preview__frame, .api-lifestyle-preview__missing { width: min(100%, calc((100dvh - 18rem) * 0.8)); margin-inline: auto; }
        }
    </style>

    <div class="api-lifestyle-preview__stage" x-bind:class="{ 'is-full': full }">
        <div @class(['api-lifestyle-preview__compare' => !empty($currentImageUrl)])>
        @if (!empty($currentImageUrl))
            <div>
                <p class="api-lifestyle-preview__label">Existing photograph</p>
                <div class="api-lifestyle-preview__frame">
                    <img src="{{ $currentImageUrl }}" alt="Existing photograph">
                </div>
            </div>
        @endif
        <div>
        @if ($imageUrl)
            <p class="api-lifestyle-preview__label" @if (empty($currentImageUrl)) x-text="full ? 'Full image' : 'Storefront preview · 4:5'" @endif>{{ !empty($currentImageUrl) ? 'Proposed replacement' : 'Storefront preview · 4:5' }}</p>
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
        @else
            <div class="api-lifestyle-preview__missing">The submitted image is not available to preview.</div>
        @endif
        </div>
        </div>
    </div>

    <dl class="api-lifestyle-preview__details">
        @if (!empty($productName) || !empty($sku) || !empty($productUrl))
            <div>
                @if (!empty($productName))
                    <div>
                        <dt>Product</dt>
                        <dd>{{ $productName }}</dd>
                    </div>
                @endif
                @if (!empty($sku))
                    <div>
                        <dt>SKU</dt>
                        <dd>{{ $sku }}</dd>
                    </div>
                @endif
                @if (!empty($productType))
                    <div>
                        <dt>Product type</dt>
                        <dd>{{ $productType }}</dd>
                    </div>
                @endif
                @if (!empty($productUrl))
                    <div>
                        <dt>CMS record</dt>
                        <dd><a href="{{ $productUrl }}" target="_blank" rel="noopener">Open product</a></dd>
                    </div>
                @endif
            </div>
        @endif
        @if (!empty($imageType) || !empty($operation))
            <div class="api-lifestyle-preview__positions">
                @if (!empty($imageType))
                    <div>
                        <dt>Image type</dt>
                        <dd>{{ $imageType }}</dd>
                    </div>
                @endif
                @if (!empty($operation))
                    <div>
                        <dt>Operation</dt>
                        <dd>{{ $operation }}</dd>
                    </div>
                @endif
            </div>
        @endif
        <div>
            <dt>Agent</dt>
            <dd>{{ $agent }}</dd>
        </div>
        @if (!empty($productStatus))
            <div>
                <dt>Product status</dt>
                <dd>{{ $productStatus }}</dd>
            </div>
        @endif
        @if (!empty($targetPosition))
            <div>
                <dt>Target position</dt>
                <dd>{{ $targetPosition }}</dd>
            </div>
        @endif
        <div>
            <dt>Submission date</dt>
            <dd>{{ $submittedAt }}</dd>
        </div>
        <div class="api-lifestyle-preview__positions">
            <div>
                <dt>Requested position</dt>
                <dd>{{ $requestedPosition }}</dd>
            </div>
            <div>
                <dt>Actual insertion position</dt>
                <dd>{{ $insertionPosition }}</dd>
            </div>
        </div>
        <div>
            <dt>Alt text</dt>
            <dd>{{ $altText }}</dd>
        </div>
        @if (!empty($reviewStatus) || !empty($reviewer) || !empty($reviewedAt) || !empty($rejectionReason))
            @if (!empty($reviewStatus))
                <div>
                    <dt>Review outcome</dt>
                    <dd>{{ $reviewStatus }}</dd>
                </div>
            @endif
            @if (!empty($reviewer))
                <div>
                    <dt>Reviewer</dt>
                    <dd>{{ $reviewer }}</dd>
                </div>
            @endif
            @if (!empty($reviewedAt))
                <div>
                    <dt>Review date</dt>
                    <dd>{{ $reviewedAt }}</dd>
                </div>
            @endif
            @if (!empty($rejectionReason))
                <div>
                    <dt>Rejection reason</dt>
                    <dd>{{ $rejectionReason }}</dd>
                </div>
            @endif
        @endif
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
