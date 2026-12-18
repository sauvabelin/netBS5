import { Controller } from '@hotwired/stimulus';

/*
 * Shows a one-time-code field as separate digit boxes.
 *
 * There is still a single real <input> (autocomplete="one-time-code"), laid
 * transparently over the boxes, so SMS/email autofill, password managers and
 * paste keep working. Without JS the plain input is shown.
 *
 *   <div data-controller="otp-input">
 *       <input data-otp-input-target="input" autocomplete="one-time-code" ...>
 *   </div>
 */
export default class extends Controller {
    static targets = ['input'];
    static values = { length: { type: Number, default: 6 } };

    connect() {
        const input = this.inputTarget;
        input.maxLength = this.lengthValue;
        input.pattern = `[0-9]{${this.lengthValue}}`;

        this.slots = Array.from({ length: this.lengthValue }, () => {
            const slot = document.createElement('span');
            slot.className = 'otp-input__slot';
            slot.setAttribute('aria-hidden', 'true');
            return slot;
        });
        this.slotBox = document.createElement('div');
        this.slotBox.className = 'otp-input__slots';
        this.slotBox.append(...this.slots);
        this.element.prepend(this.slotBox);
        this.element.classList.add('otp-input');

        this.sync = this.sync.bind(this);
        this.moveCaretToEnd = this.moveCaretToEnd.bind(this);
        input.addEventListener('input', this.sync);
        input.addEventListener('focus', this.sync);
        input.addEventListener('blur', this.sync);
        input.addEventListener('focus', this.moveCaretToEnd);
        input.addEventListener('click', this.moveCaretToEnd);
        this.sync();
    }

    disconnect() {
        const input = this.inputTarget;
        input.removeEventListener('input', this.sync);
        input.removeEventListener('focus', this.sync);
        input.removeEventListener('blur', this.sync);
        input.removeEventListener('focus', this.moveCaretToEnd);
        input.removeEventListener('click', this.moveCaretToEnd);
        this.slotBox.remove();
        this.element.classList.remove('otp-input');
    }

    sync() {
        const input = this.inputTarget;
        // Autofill / paste may bring spaces or dashes ("123 456").
        const digits = input.value.replace(/\D/g, '').slice(0, this.lengthValue);
        if (digits !== input.value) input.value = digits;

        const focused = document.activeElement === input;
        const active = Math.min(digits.length, this.lengthValue - 1);
        this.slots.forEach((slot, i) => {
            slot.textContent = digits[i] ?? '';
            slot.classList.toggle('is-filled', i < digits.length);
            slot.classList.toggle('is-active', focused && i === active);
        });
    }

    // Editing happens at the end only: the boxes don't support a mid-code caret.
    moveCaretToEnd() {
        const input = this.inputTarget;
        requestAnimationFrame(() => input.setSelectionRange(input.value.length, input.value.length));
    }
}
