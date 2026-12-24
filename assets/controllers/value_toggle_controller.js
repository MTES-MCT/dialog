import { Controller } from '@hotwired/stimulus';

/**
 * Affiche ou masque des sections d'un formulaire selon la valeur d'une liste déroulante.
 *
 * Chaque section porte soit `data-shown-for` (affichée pour cette seule valeur),
 * soit `data-hidden-for` (masquée pour cette seule valeur).
 *
 * L'état est aussi appliqué au chargement : il reste juste quand le formulaire
 * est réaffiché avec la valeur soumise, après une erreur de validation.
 */
export default class extends Controller {
    static targets = ['source', 'section'];

    connect() {
        this.update();
    }

    update() {
        const value = this.sourceTarget.value;

        this.sectionTargets.forEach((section) => {
            section.hidden = 'shownFor' in section.dataset
                ? section.dataset.shownFor !== value
                : section.dataset.hiddenFor === value;
        });
    }
}
