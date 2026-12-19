(function () {
    'use strict';

    // Druck/PDF: alle aufklappbaren Bereiche vor dem Druck öffnen, danach den alten Zustand wiederherstellen.
    var opened = [];

    window.addEventListener('beforeprint', function () {
        opened = [];
        document.querySelectorAll('details.grant-item, details.grant-hint-block').forEach(function (element) {
            if (!element.open) {
                element.open = true;
                opened.push(element);
            }
        });
    });

    window.addEventListener('afterprint', function () {
        opened.forEach(function (element) {
            element.open = false;
        });
        opened = [];
    });

    var button = document.querySelector('[data-grant-print]');
    if (button) {
        button.addEventListener('click', function () {
            window.print();
        });
    }
})();
