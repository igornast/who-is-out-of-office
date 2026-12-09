import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['button', 'label'];

    static values = {
        text: String,
        copiedLabel: String,
    };

    connect() {
        this.originalLabel = this.labelTarget.textContent;

        if (!navigator.clipboard?.writeText) {
            this.buttonTarget.hidden = true;
        }
    }

    async copy() {
        try {
            await navigator.clipboard.writeText(this.textValue);
        } catch {
            return;
        }

        clearTimeout(this.resetTimer);
        this.labelTarget.textContent = this.copiedLabelValue;
        this.resetTimer = window.setTimeout(() => {
            this.labelTarget.textContent = this.originalLabel;
        }, 2000);
    }

    disconnect() {
        clearTimeout(this.resetTimer);
    }
}
