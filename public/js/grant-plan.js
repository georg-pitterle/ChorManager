(function () {
    'use strict';

    // Kostenplan: Zeilen hinzufügen und entfernen. Gespeichert wird die ganze Tabelle auf einmal;
    // leere Zeilen ignoriert der Server.
    var form = document.querySelector('[data-grant-plan]');
    if (!form) {
        return;
    }

    var body = form.querySelector('[data-plan-body]');
    var template = form.querySelector('[data-plan-template]');
    var nextIndex = body.querySelectorAll('[data-plan-row]').length;

    form.querySelector('[data-plan-add]').addEventListener('click', function () {
        var row = template.content.firstElementChild.cloneNode(true);
        row.querySelectorAll('[id], [for], [name]').forEach(function (element) {
            ['id', 'for', 'name'].forEach(function (attribute) {
                if (element.hasAttribute(attribute)) {
                    element.setAttribute(
                        attribute,
                        element.getAttribute(attribute).split('__INDEX__').join(String(nextIndex))
                    );
                }
            });
        });
        nextIndex += 1;
        body.appendChild(row);
    });

    form.addEventListener('click', function (event) {
        var button = event.target.closest('[data-plan-remove]');
        if (button) {
            button.closest('[data-plan-row]').remove();
        }
    });
})();
