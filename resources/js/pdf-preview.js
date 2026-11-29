import workerUrl from 'pdfjs-dist/legacy/build/pdf.worker.min.mjs?url';

window.infravoPdfPreview = (url, messages = {}) => {
    let loadingTask;
    let pdfDocument;
    let renderTask;
    let renderVersion = 0;
    let disposed = false;
    let resizeObserver;
    let observedWidth = 0;

    return {
        loading: true,
        rendering: false,
        ready: false,
        error: null,
        pageNumber: 1,
        pageCount: 0,
        zoom: 1,

        async init() {
            try {
                const pdfjs = await import('pdfjs-dist/legacy/build/pdf.mjs');
                if (disposed) {
                    return;
                }
                pdfjs.GlobalWorkerOptions.workerSrc = workerUrl;
                const assets = new URL(import.meta.env.BASE_URL + 'pdfjs/', window.location.origin);
                loadingTask = pdfjs.getDocument({
                    url,
                    withCredentials: true,
                    isEvalSupported: false,
                    enableXfa: false,
                    cMapUrl: new URL('cmaps/', assets).href,
                    cMapPacked: true,
                    standardFontDataUrl: new URL('standard_fonts/', assets).href,
                    wasmUrl: new URL('wasm/', assets).href,
                });
                pdfDocument = await loadingTask.promise;
                if (disposed) {
                    return;
                }
                this.pageCount = pdfDocument.numPages;
                this.loading = false;
                await this.$nextTick();
                resizeObserver = new ResizeObserver(([entry]) => {
                    const width = Math.round(entry.contentRect.width);
                    if (width > 32 && width !== observedWidth) {
                        observedWidth = width;
                        this.renderPage();
                    }
                });
                resizeObserver.observe(this.$refs.pages);
                await this.renderPage();
            } catch {
                if (!disposed) {
                    this.loading = false;
                    this.error = messages.loadFailed ?? 'The PDF could not be loaded. Please download the file.';
                }
            }
        },

        async renderPage() {
            if (!pdfDocument || disposed || this.$refs.pages.clientWidth <= 32) {
                return;
            }
            const version = ++renderVersion;
            renderTask?.cancel();
            this.rendering = true;
            try {
                const page = await pdfDocument.getPage(this.pageNumber);
                if (disposed || version !== renderVersion) {
                    return;
                }
                const original = page.getViewport({ scale: 1 });
                const width = Math.max(1, Math.min(this.$refs.pages.clientWidth - 32, 960)) * this.zoom;
                const viewport = page.getViewport({ scale: width / original.width });
                const pixelRatio = Math.min(window.devicePixelRatio || 1, 2);
                const canvas = this.$refs.canvas;
                canvas.width = Math.floor(viewport.width * pixelRatio);
                canvas.height = Math.floor(viewport.height * pixelRatio);
                canvas.style.width = viewport.width + 'px';
                canvas.style.height = viewport.height + 'px';
                renderTask = page.render({
                    canvasContext: canvas.getContext('2d'),
                    viewport,
                    transform: pixelRatio === 1 ? null : [pixelRatio, 0, 0, pixelRatio, 0, 0],
                });
                await renderTask.promise;
                if (!disposed && version === renderVersion) {
                    this.ready = true;
                    this.rendering = false;
                }
            } catch (error) {
                if (!disposed && version === renderVersion && error.name !== 'RenderingCancelledException') {
                    this.rendering = false;
                    this.error = messages.pageFailed ?? 'This PDF page could not be displayed. Please download the file.';
                }
            }
        },

        previousPage() {
            if (this.pageNumber > 1) {
                this.pageNumber--;
                this.$refs.pages.scrollTop = 0;
                this.renderPage();
            }
        },

        nextPage() {
            if (this.pageNumber < this.pageCount) {
                this.pageNumber++;
                this.$refs.pages.scrollTop = 0;
                this.renderPage();
            }
        },

        zoomIn() {
            this.zoom = Math.min(3, this.zoom + 0.25);
            this.renderPage();
        },

        zoomOut() {
            this.zoom = Math.max(1, this.zoom - 0.25);
            this.renderPage();
        },

        destroy() {
            disposed = true;
            resizeObserver?.disconnect();
            renderVersion++;
            renderTask?.cancel();
            loadingTask?.destroy().catch(() => {});
        },
    };
};
