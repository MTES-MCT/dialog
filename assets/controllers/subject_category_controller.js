import { Controller } from "@hotwired/stimulus"

/**
 * Pré-remplit la nature de l'arrêté (temporaire / permanent) d'après l'objet sélectionné.
 *
 * Chaque <option> de l'objet porte dans data-category la nature qui s'en déduit.
 * Une option sans data-category (« Autre », aucun objet) laisse la nature telle quelle.
 */
export default class extends Controller {
    static targets = ["category"];

    sync(event) {
        const category = event.target.selectedOptions[0]?.dataset.category;

        if (category) {
            this.categoryTarget.value = category;
        }
    }
}
