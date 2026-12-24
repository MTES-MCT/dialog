// @ts-check
// @vitest-environment jsdom
import { describe, it, expect, afterEach } from 'vitest';
import { Application } from '@hotwired/stimulus';
import ValueToggleController from './value_toggle_controller';

/** @param {string} selected - type d'organisation sélectionné à l'affichage du formulaire */
const formHtml = (selected) => `
    <form data-controller="value-toggle">
        <select id="type" data-value-toggle-target="source" data-action="change->value-toggle#update">
            <option value="insee" ${selected === 'insee' ? 'selected' : ''}>Commune</option>
            <option value="region" ${selected === 'region' ? 'selected' : ''}>Région</option>
            <option value="dir" ${selected === 'dir' ? 'selected' : ''}>DIR</option>
        </select>
        <div id="code" data-value-toggle-target="section" data-hidden-for="dir"></div>
        <div id="departments" data-value-toggle-target="section" data-shown-for="dir"></div>
    </form>
`;

describe('value_toggle_controller', () => {
    /** @type {Application} */
    let application;

    const nextTick = () => new Promise((resolve) => setTimeout(resolve, 0));

    /** @param {string} id */
    const isHidden = (id) => /** @type {HTMLElement} */ (document.getElementById(id)).hidden;

    /** @param {string} selected */
    const displayForm = async (selected) => {
        application = Application.start();
        application.register('value-toggle', ValueToggleController);
        document.body.innerHTML = formHtml(selected);
        await nextTick();
    };

    /** @param {string} value */
    const selectType = (value) => {
        const select = /** @type {HTMLSelectElement} */ (document.getElementById('type'));
        select.value = value;
        select.dispatchEvent(new Event('change', { bubbles: true }));
    };

    afterEach(async () => {
        document.body.innerHTML = '';
        await nextTick();
        application.stop();
    });

    it('applique l\'état dès l\'affichage du formulaire', async () => {
        await displayForm('dir');

        expect(isHidden('code')).toBe(true);
        expect(isHidden('departments')).toBe(false);
    });

    it('masque les sections réservées à une autre valeur', async () => {
        await displayForm('insee');

        expect(isHidden('code')).toBe(false);
        expect(isHidden('departments')).toBe(true);
    });

    it('suit les changements de valeur', async () => {
        await displayForm('insee');

        selectType('dir');
        expect(isHidden('code')).toBe(true);
        expect(isHidden('departments')).toBe(false);

        selectType('region');
        expect(isHidden('code')).toBe(false);
        expect(isHidden('departments')).toBe(true);
    });
});
