define(['bootstrap', 'TYPO3/CMS/Core/DocumentService'], function (bootstrap, documentService) {
    documentService.ready().then(() => {
        const buttons = document.querySelectorAll('[data-glossary-help]');
        buttons.forEach((button) => new bootstrap.Tooltip(button, { container: 'body', trigger: 'hover focus' }));
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                buttons.forEach((button) => bootstrap.Tooltip.getInstance(button)?.hide());
            }
        });
    });
});
