// @ts-check
// @vitest-environment jsdom
import { describe, it, expect, beforeEach, afterEach } from 'vitest';
import { Application } from '@hotwired/stimulus';
import SubjectCategoryController from './subject_category_controller';

const FORM_HTML = `
    <form data-controller="subject-category">
        <select id="subject" data-action="change->subject-category#sync">
            <option value="">Sélectionner l'objet de l'arrêté</option>
            <option value="roadMaintenance" data-category="temporaryRegulation">Travaux</option>
            <option value="permanentRegulation" data-category="permanentRegulation">Réglementation permanente</option>
            <option value="other">Autre</option>
        </select>
        <select id="category" data-subject-category-target="category">
            <option value="">Sélectionner la nature de l'arrêté</option>
            <option value="permanentRegulation">Permanent</option>
            <option value="temporaryRegulation">Temporaire</option>
        </select>
    </form>
`;

describe('subject_category_controller', () => {
    /** @type {Application} */
    let application;

    const nextTick = () => new Promise((resolve) => setTimeout(resolve, 0));

    /** @returns {HTMLSelectElement} */
    const select = (id) => /** @type {HTMLSelectElement} */ (document.getElementById(id));

    /** @param {string} value - objet de l'arrêté choisi par l'utilisateur */
    const selectSubject = (value) => {
        select('subject').value = value;
        select('subject').dispatchEvent(new Event('change', { bubbles: true }));
    };

    beforeEach(async () => {
        application = Application.start();
        application.register('subject-category', SubjectCategoryController);
        document.body.innerHTML = FORM_HTML;
        await nextTick();
    });

    afterEach(async () => {
        document.body.innerHTML = '';
        await nextTick();
        application.stop();
    });

    it('pré-remplit la nature déduite de l\'objet', () => {
        selectSubject('roadMaintenance');
        expect(select('category').value).toBe('temporaryRegulation');

        selectSubject('permanentRegulation');
        expect(select('category').value).toBe('permanentRegulation');
    });

    it('laisse la nature inchangée quand l\'objet laisse le choix', () => {
        select('category').value = 'permanentRegulation';

        selectSubject('other');
        expect(select('category').value).toBe('permanentRegulation');

        selectSubject('');
        expect(select('category').value).toBe('permanentRegulation');
    });

    it('ne remplit pas la nature tant qu\'aucun objet ne l\'impose', () => {
        selectSubject('other');
        expect(select('category').value).toBe('');
    });
});
