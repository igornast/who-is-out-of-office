import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static values = { maxBytes: Number, message: String, errorsId: String };

    check() {
        this.clearMessage();

        const file = this.element.files[0];
        if (!file || file.size <= this.maxBytesValue) {
            return;
        }

        this.element.value = '';
        this.showMessage();
        this.dispatch('rejected');
    }

    clearMessage() {
        const container = this.errorsContainer();
        if (container) {
            container.replaceChildren();
        }

        this.ownMessage?.remove();
        this.ownMessage = null;
    }

    showMessage() {
        const message = document.createElement('div');
        message.className = 'invalid-feedback d-block';
        message.textContent = this.messageValue;

        const container = this.errorsContainer();
        if (container) {
            container.appendChild(message);
            return;
        }

        this.element.parentElement.after(message);
        this.ownMessage = message;
    }

    errorsContainer() {
        return this.errorsIdValue ? document.getElementById(this.errorsIdValue) : null;
    }
}
