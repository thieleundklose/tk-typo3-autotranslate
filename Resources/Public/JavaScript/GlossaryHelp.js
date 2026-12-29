import { Tooltip } from 'bootstrap';
import documentService from '@typo3/core/document-service.js';

documentService.ready().then(() => {
    const buttons = document.querySelectorAll('[data-glossary-help]');
    buttons.forEach((button) => new Tooltip(button, { container: 'body', trigger: 'hover focus' }));
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            buttons.forEach((button) => Tooltip.getInstance(button)?.hide());
        }
    });
});
