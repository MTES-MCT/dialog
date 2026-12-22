// @ts-check
// @vitest-environment jsdom
import { describe, it, expect, beforeAll, vi } from 'vitest';
import { registerTurboEventHandlers } from './lib';

describe('registerTurboEventHandlers', () => {
    beforeAll(() => {
        registerTurboEventHandlers();
    });

    const dispatchFrameMissing = (response) => {
        const visit = vi.fn();
        const event = new CustomEvent('turbo:frame-missing', {
            detail: { response, visit },
            cancelable: true,
        });
        document.dispatchEvent(event);

        return { event, visit };
    };

    it('affiche en pleine page la destination d’une redirection (session expirée…)', () => {
        const response = { status: 200, redirected: true, url: 'http://localhost/login', headers: new Headers() };

        const { event, visit } = dispatchFrameMissing(response);

        expect(event.defaultPrevented).toBe(true);
        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit).toHaveBeenCalledWith(response);
    });

    it('laisse Turbo gérer une réponse sans redirection', () => {
        const response = { status: 404, redirected: false, url: 'http://localhost/_fragment/x', headers: new Headers() };

        const { event, visit } = dispatchFrameMissing(response);

        expect(event.defaultPrevented).toBe(false);
        expect(visit).not.toHaveBeenCalled();
    });
});
