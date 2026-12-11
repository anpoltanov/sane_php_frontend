import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = [
        'form',
        'device',
        'resolution',
        'filename',
        'submitButton',
        'preview',
        'previewImage',
        'status',
        'format',
        'downloadButton',
        'sizeEstimate',
    ];

    static values = {
        downloadTemplate: String,
        estimateTemplate: String,
        optionsUrl: String,
    };

    scanId = null;

    estimateToken = 0;

    async changeDevice() {
        if (!this.hasDeviceTarget || !this.hasResolutionTarget) {
            return;
        }

        const device = this.deviceTarget.value;
        const url = `${this.optionsUrlValue}?device=${encodeURIComponent(device)}`;

        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' } });
            const data = await response.json();
            if (!response.ok || data.error) {
                this.showStatus(data.error || 'Could not load scanner options', true);
                return;
            }

            const current = this.resolutionTarget.value;
            this.resolutionTarget.innerHTML = (data.resolutions || [])
                .map((resolution) => {
                    const selected = String(resolution) === String(current) ? ' selected' : '';
                    return `<option value="${resolution}"${selected}>${resolution}</option>`;
                })
                .join('');
        } catch (error) {
            this.showStatus('Could not load scanner options', true);
        }
    }

    async submit(event) {
        event.preventDefault();
        if (!this.hasFormTarget) {
            return;
        }

        this.setBusy(true);
        this.showStatus('Scanning…');

        try {
            const response = await fetch(this.formTarget.action, {
                method: 'POST',
                body: new FormData(this.formTarget),
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });
            const data = await response.json();
            if (!response.ok || data.error) {
                this.showStatus(data.error || 'Scan failed', true);
                return;
            }

            this.scanId = data.scanId;
            if (this.hasFilenameTarget && typeof data.fileName === 'string') {
                this.filenameTarget.value = data.fileName;
            }
            if (this.hasPreviewImageTarget) {
                this.previewImageTarget.src = data.previewUrl;
            }
            if (this.hasPreviewTarget) {
                this.previewTarget.classList.remove('d-none');
                this.previewTarget.hidden = false;
            }
            this.showStatus('Scan complete. Choose a file name and format, then download.', false);
            this.updateSizeEstimate();
        } catch (error) {
            this.showStatus('Scan failed', true);
        } finally {
            this.setBusy(false);
        }
    }

    changeFormat() {
        this.updateSizeEstimate();
    }

    download(event) {
        event.preventDefault();
        if (!this.scanId) {
            this.showStatus('Scan an image first', true);
            return;
        }

        const format = this.selectedFormat();
        const filename = this.hasFilenameTarget ? this.filenameTarget.value : '';
        const url = this.downloadTemplateValue.replace('00000000000000000000000000000000', this.scanId);
        const params = new URLSearchParams({ format, filename });
        window.location.href = `${url}?${params.toString()}`;
    }

    selectedFormat() {
        const formatInput = this.formatTargets.find((input) => input.checked);
        return formatInput ? formatInput.value : 'jpeg';
    }

    async updateSizeEstimate() {
        if (!this.hasSizeEstimateTarget) {
            return;
        }
        if (!this.scanId || !this.hasEstimateTemplateValue) {
            this.sizeEstimateTarget.textContent = 'Estimated size: …';
            return;
        }

        const token = ++this.estimateToken;
        const format = this.selectedFormat();
        this.sizeEstimateTarget.textContent = 'Estimated size: …';

        try {
            const url = this.estimateTemplateValue.replace('00000000000000000000000000000000', this.scanId);
            const response = await fetch(`${url}?format=${encodeURIComponent(format)}`, {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });
            const data = await response.json();
            if (token !== this.estimateToken) {
                return;
            }
            const bytes = Number(data.bytes);
            if (!response.ok || !Number.isFinite(bytes) || bytes < 0) {
                this.sizeEstimateTarget.textContent = 'Estimated size: unavailable';
                return;
            }
            this.sizeEstimateTarget.textContent = `Estimated size: ${this.formatBytes(bytes)}`;
        } catch (error) {
            if (token !== this.estimateToken) {
                return;
            }
            this.sizeEstimateTarget.textContent = 'Estimated size: unavailable';
        }
    }

    formatBytes(bytes) {
        if (bytes < 1024) {
            return `${Math.round(bytes)} B`;
        }

        const units = ['KB', 'MB', 'GB'];
        let value = bytes / 1024;
        let unit = 0;
        while (value >= 1024 && unit < units.length - 1) {
            value /= 1024;
            unit += 1;
        }

        const rounded = value >= 10 ? value.toFixed(0) : value.toFixed(1);
        return `${rounded} ${units[unit]}`;
    }

    showStatus(message, isError = false) {
        if (!this.hasStatusTarget) {
            return;
        }

        this.statusTarget.textContent = message;
        this.statusTarget.classList.remove('d-none', 'alert-danger', 'alert-info', 'alert-success');
        this.statusTarget.classList.add(isError ? 'alert-danger' : 'alert-info');
    }

    setBusy(busy) {
        if (this.hasSubmitButtonTarget) {
            this.submitButtonTarget.disabled = busy;
        }
        if (this.hasDownloadButtonTarget) {
            this.downloadButtonTarget.disabled = busy;
        }
    }
}
