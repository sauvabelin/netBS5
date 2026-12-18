import { Controller } from '@hotwired/stimulus';

// Prints the current page (e.g. the backup codes on "Mon compte").
export default class extends Controller {
    print() {
        window.print();
    }
}
