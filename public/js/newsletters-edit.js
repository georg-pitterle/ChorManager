/**
 * Darf der offene Editor seine Sperre gerade verlängern?
 *
 * Zwei Bedingungen, beide mit eigenem Anlass:
 *
 * - Das Formular muss noch im Dokument stehen. Beim Schließen des Fensters leert die
 *   Übersicht ihren Inhalt; das Intervall läuft danach ins Leere weiter.
 * - Die Seite darf nicht verborgen sein. Verborgen heißt hier: Die Sperre ist abgegeben
 *   (siehe die Freigabe an visibilitychange unten). Ein vergessener Hintergrund-Tab holte
 *   sie sonst zehn Minuten später wieder zurück - `renewLock()` legt sie über
 *   `acquireLock()` neu an, es verlängert nicht bloß eine bestehende.
 *
 * Eine Schonfrist, die die Sperre über das Verbergen hinaus hielte, stand in Lauf 119 zur
 * Entscheidung und ist gemessen gescheitert: Sie heißt zwangsläufig, dass eine Sperre die
 * Seite überlebt, und dann bleibt als Freigabe nur der Abbau des Dokuments - der Weg, der
 * unter Last verloren geht. Siehe den Kommentar an der Freigabe unten.
 */
function shouldRenewLock(visibilityState, formStillInDocument) {
    return formStillInDocument && visibilityState !== "hidden";
}

/**
 * Steht im Editor Text, den der Server noch nicht hat?
 *
 * Solange kein Sicherungsstand bekannt ist, ist `lastSavedSnapshot` null, und der Vergleich
 * fällt von selbst auf "ja" - `createSnapshot()` gibt immer eine Zeichenkette zurück. Das ist
 * die sichere Richtung: Wer nicht weiß, ob gesichert wurde, verwirft nicht. Eine eigene
 * Abfrage auf null stand hier und war totes Beiwerk; sie ließ sich entfernen, ohne dass ein
 * Wächter das merkte.
 */
function hasUnsavedChanges(currentSnapshot, lastSavedSnapshot) {
    return currentSnapshot !== lastSavedSnapshot;
}

/**
 * Was passiert, wenn jemand anderes den offenen Entwurf übernommen hat?
 *
 * Bis Review-Lauf 119 immer dasselbe: `window.location.reload()` - und damit war jedes
 * Zeichen seit dem letzten geglückten Speichern weg. Ein Schutz über `beforeunload` fehlt,
 * und das Speichern kann in genau diesem Augenblick nicht mehr greifen, weil die Sperre
 * nicht mehr dieser Sitzung gehört: `NewsletterController::update()` antwortet mit 403.
 * Erreichbar war das vor allem über einen Tab-Wechsel, der die Sperre abgibt.
 *
 * - "keep": Es steht ungespeicherter Text da. Die Seite bleibt, wie sie ist, der Text
 *   bleibt im Feld, und ein Hinweis nennt die übernehmende Person. Nichts wird verworfen.
 * - "reload" / "close": Nichts zu verlieren - die Seite holt sich den neuen Stand, der
 *   Fenster-Weg schließt sich wie bisher.
 *
 * Antwort 3A aus Lauf 119. Die Alternative, die Sperre über den Tab-Wechsel hinaus zu
 * halten, ist an der Freigabe gescheitert (siehe den Kommentar dort).
 */
function takeoverAction(unsavedChanges, isModalView) {
    if (unsavedChanges) {
        return "keep";
    }

    return isModalView ? "close" : "reload";
}

/**
 * Baut ein minimales HTML-Dokument für den eingebetteten Vorschau-Rahmen, wenn preview-render
 * fehlschlägt. Die Fehlermeldung stammt aus der JSON-Antwort des Endpunkts (statische, vom
 * Server formulierte Texte) oder fällt auf einen Standardtext zurück; textContent entschärft
 * sie in jedem Fall, bevor sie ins Markup wandert.
 */
function errorPreviewDocument(responseText) {
    let message = "Vorschau konnte nicht geladen werden.";

    try {
        const data = JSON.parse(responseText);
        if (data && typeof data.error === "string" && data.error !== "") {
            message = data.error;
        }
    } catch (_error) {
        // Antwort war kein JSON, Standardmeldung bleibt bestehen.
    }

    const paragraph = document.createElement("p");
    paragraph.textContent = message;

    return `<!DOCTYPE html><html lang="de"><body>${paragraph.outerHTML}</body></html>`;
}

/**
 * Meldung für einen Speichervorgang, der ohne neue Antwort des Servers endet. "unchanged": seit
 * dem letzten Sichern hat sich nichts geändert - meist hat das Speichern im Hintergrund den Stand
 * schon gesichert. "failed": Netzwerkfehler, Fehlerstatus oder keine lesbare Antwort.
 *
 * Ein Klick bekommt immer eine Antwort, sonst wirkt der Knopf tot. Das Speichern im Hintergrund
 * schweigt, solange es gelingt - alle 30 Sekunden ein Erfolgsstreifen wäre nur Lärm. Ein
 * **Fehlschlag** meldet sich dagegen auch dort: Er blieb bis Review-Lauf 119 stumm, und genau
 * das traf die Seite, sobald sie ihre Sperre abgegeben hatte. Wer nichts hört, hält seinen Text
 * für gesichert.
 */
function saveFeedback(outcome, isManual) {
    if (outcome === "failed") {
        return {
            type: "danger",
            message: isManual
                ? "Fehler beim Speichern"
                : "Automatisches Speichern fehlgeschlagen – bitte auf „Entwurf speichern“ klicken.",
        };
    }

    if (!isManual) {
        return null;
    }

    return { type: "success", message: "Newsletter gespeichert" };
}

function initNewsletterEdit() {
    const editForm = document.getElementById("edit-newsletter-form");
    const sendForm = document.getElementById("send-form");
    if (!editForm || !sendForm) {
        return;
    }

    if (editForm.getAttribute("data-newsletter-edit-init") === "1") {
        return;
    }
    editForm.setAttribute("data-newsletter-edit-init", "1");

    const isModalView = editForm.getAttribute("data-is-modal") === "1";
    const newsletterId = editForm.getAttribute("data-newsletter-id") || "";
    const newsletterUpdateUrl = editForm.getAttribute("action") || "";
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";

    const projectSelect = document.getElementById("project_id");
    const titleInput = document.getElementById("title");
    const recipientCountBadge = document.getElementById("recipient-count-badge");
    const recipientCountStatus = document.getElementById("recipient-count-status");
    const eventSelect = editForm.querySelector("[data-newsletter-event-ids]");
    const saveDraftButton = document.getElementById("save-draft-btn");
    const previewButton = document.getElementById("preview-btn");
    const sendButton = document.getElementById("send-newsletter-btn");
    const saveTemplateButton = document.getElementById("save-template-btn");
    const templateNameInput = document.getElementById("template_name");
    const templateDescriptionInput = document.getElementById("template_description");

    // Ein Newsletter ohne aufgelöste Empfänger darf nicht versendet werden.
    // Der Server prüft es ebenfalls; hier geht es nur um die klare Anzeige.
    function applyRecipientCount(count) {
        if (recipientCountBadge) {
            recipientCountBadge.textContent = String(count);
        }

        if (!sendButton) {
            return;
        }

        const hasRecipients = Number(count) > 0;
        sendButton.disabled = !hasRecipients;
        sendButton.title = hasRecipients ? "" : "Kein Empfänger ausgewählt";
    }

    let lastSavedSnapshot = null;

    /**
     * Die laufenden Intervalle dieser Seite: Verlängern, Abgleich der Sperre, Speichern im
     * Hintergrund. Gesammelt, weil die Übernahme durch jemand anderes sie alle beendet -
     * danach ist hier nichts mehr zu tun, und jedes weitere Speichern liefe in die 403 von
     * update() und übermalte den Hinweis mit einem Fehlerstreifen.
     */
    const editingIntervals = [];

    function stopEditingIntervals() {
        editingIntervals.forEach(clearInterval);
        editingIntervals.length = 0;
    }

    /**
     * Hat die Bearbeiten-SEITE ihre Sperre gerade abgegeben?
     *
     * Verborgen heißt abgegeben (siehe die Freigabe weiter unten). Das Speichern im
     * Hintergrund fragt danach, weil `NewsletterController::update()` ohne Sperre mit 403
     * abweist - es lief bis Lauf 119 dagegen an, und zwar stumm. Der Fenster-Weg gibt erst
     * beim Schließen frei und ist deshalb nie betroffen.
     */
    function lockGivenUpWhileHidden() {
        return !isModalView && document.visibilityState === "hidden";
    }

    let saveInProgress = false;
    // Merkt sich die zuletzt angezeigte Warnung, damit ein automatischer
    // Hintergrund-Speicherlauf (alle 30 Sekunden) nicht bei jedem Durchlauf
    // erneut auf denselben unbekannten Platzhalter hinweist und die
    // Redaktion damit unterbricht. Ändert sich die Menge der unbekannten
    // Token, erscheint der Hinweis erneut.
    let lastWarningSignature = null;

    /**
     * Nimmt den Meldungsstreifen weg.
     *
     * Eigene Funktion, weil showEditAlert() nur ersetzt und bei leerer Meldung gleich
     * zurückkommt - ein Fehlerstreifen blieb danach stehen, auch wenn das nächste
     * Speichern längst gelungen war.
     */
    function clearEditAlert() {
        editForm.querySelectorAll('.newsletter-edit-alert').forEach(alertEl => {
            alertEl.remove();
        });
    }

    /**
     * Der Hinweis nach einer Übernahme durch jemand anderes.
     *
     * Bewusst nicht der Streifen von showEditAlert(): Der ist die Rückmeldung eines
     * Speichervorgangs und wird von jedem nächsten ersetzt oder von clearEditAlert()
     * weggeräumt. Dieser hier ist ein Endzustand - er muss stehen bleiben, auch wenn danach
     * noch ein Speichern scheitert, und er trägt den Knopf, mit dem der Text in die
     * Zwischenablage geht. Deshalb eigene Klasse und kein Schließen-Knopf.
     */
    function showTakeoverNotice(lockedByUser) {
        if (editForm.querySelector(".newsletter-takeover-notice")) {
            return;
        }

        const wrapper = document.createElement("div");
        wrapper.className = "alert alert-warning newsletter-takeover-notice";
        wrapper.setAttribute("role", "alert");

        const text = document.createElement("div");
        text.textContent = lockedByUser
            ? `${lockedByUser} bearbeitet diesen Newsletter jetzt. Deine letzten Änderungen `
                + "konnten nicht mehr gespeichert werden - sie stehen noch in diesem Fenster. "
                + "Bitte sichere sie, bevor du die Seite neu lädst."
            : "Jemand anderes bearbeitet diesen Newsletter jetzt. Deine letzten Änderungen "
                + "konnten nicht mehr gespeichert werden - sie stehen noch in diesem Fenster. "
                + "Bitte sichere sie, bevor du die Seite neu lädst.";
        wrapper.appendChild(text);

        const copyBtn = document.createElement("button");
        copyBtn.type = "button";
        copyBtn.className = "btn btn-sm btn-outline-dark mt-2";
        copyBtn.textContent = "Text in die Zwischenablage";
        copyBtn.addEventListener("click", async function () {
            const copied = await copyDraftToClipboard();
            copyBtn.textContent = copied
                ? "Kopiert"
                : "Kopieren nicht möglich - bitte von Hand markieren";
            copyBtn.disabled = copied;
        });
        wrapper.appendChild(copyBtn);

        editForm.prepend(wrapper);
    }

    /**
     * Legt Betreff und Inhalt des Entwurfs in die Zwischenablage.
     *
     * Zwei Fassungen, wo der Browser sie annimmt: HTML, damit das Einfügen in den Editor die
     * Formatierung behält, und Text für alles andere. Kennt der Browser `ClipboardItem`
     * nicht, geht wenigstens der Text hinaus.
     */
    async function copyDraftToClipboard() {
        const editor = tinymce.get("content_html");
        const title = titleInput ? titleInput.value : "";
        const html = editor ? editor.getContent() : "";
        const plain = [title, editor ? editor.getContent({ format: "text" }) : ""]
            .filter(Boolean)
            .join("\n\n");

        // Der Betreff ist Eingabe und wird nicht in HTML hineingeschrieben, sondern über
        // textContent entschärft - wie bei errorPreviewDocument() weiter oben. Er landet zwar
        // nur in der eigenen Zwischenablage, aber aus ihr auch wieder in den Entwurf.
        const heading = document.createElement("h1");
        heading.textContent = title;

        try {
            if (typeof ClipboardItem === "function" && navigator.clipboard?.write) {
                await navigator.clipboard.write([
                    new ClipboardItem({
                        "text/html": new Blob([heading.outerHTML + html], { type: "text/html" }),
                        "text/plain": new Blob([plain], { type: "text/plain" }),
                    }),
                ]);

                return true;
            }

            await navigator.clipboard.writeText(plain);

            return true;
        } catch (_error) {
            // Ohne Recht auf die Zwischenablage bleibt das Markieren von Hand - der Text
            // steht ja noch im Fenster.
            return false;
        }
    }

    function showEditAlert(type, message) {
        if (!message) {
            return;
        }

        clearEditAlert();

        const wrapper = document.createElement('div');
        wrapper.className = `alert alert-${type} alert-dismissible fade show newsletter-edit-alert`;
        wrapper.setAttribute('role', 'alert');
        wrapper.textContent = String(message);

        const closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'btn-close';
        closeBtn.setAttribute('data-bs-dismiss', 'alert');
        closeBtn.setAttribute('aria-label', 'Close');
        wrapper.appendChild(closeBtn);

        editForm.prepend(wrapper);
    }

    // Nach dem Anlegen lädt newsletters.js diesen Editor in den bestehenden Modal-Dialog nach,
    // statt eine echte Seite aufzurufen. Der Anlegen-Endpunkt liefert seine Platzhalter-Warnung
    // deshalb im JSON statt über die Sitzung (layout_modal.twig zeigt Sitzungsmeldungen ohnehin
    // nicht an). Damit newsletters.js die Warnung nach dem Nachladen mit demselben Meldungsweg
    // wie Speichern und Testmail anzeigen kann, wird die Funktion hier minimal nach außen sichtbar
    // gemacht.
    window.newsletterEditShowAlert = showEditAlert;

    /**
     * Die Empfängerauswahl steht in echten Formularfeldern (Zielgruppen-Zeilen
     * audience[...] und event_ids[]); Vorschau und Schnappschuss lesen genau
     * diese Felder aus dem Formular.
     */
    function audiencePayload() {
        const entries = [];
        new FormData(editForm).forEach((value, key) => {
            if (key.startsWith("audience[") || key === "event_ids[]") {
                entries.push([key, String(value)]);
            }
        });

        return entries;
    }

    function debounce(fn, delayMs) {
        let timer = null;
        return function debounced(...args) {
            if (timer !== null) {
                window.clearTimeout(timer);
            }

            timer = window.setTimeout(() => {
                timer = null;
                fn.apply(this, args);
            }, delayMs);
        };
    }

    // Fortlaufende Anfragenummer: Läuft eine neuere Vorschau-Abfrage bereits,
    // darf die Antwort einer älteren, überholten Abfrage das Abzeichen und
    // die Versenden-Schaltfläche nicht mehr überschreiben.
    let recipientPreviewRequestId = 0;

    async function refreshRecipientPreview() {
        if (!recipientCountBadge) {
            return;
        }

        const payload = audiencePayload();
        const requestId = ++recipientPreviewRequestId;

        if (payload.length === 0) {
            applyRecipientCount(0);
            if (recipientCountStatus) {
                recipientCountStatus.textContent = "";
            }
            return;
        }

        if (recipientCountStatus) {
            recipientCountStatus.textContent = "Aktualisiere...";
        }

        const requestData = new FormData();
        payload.forEach(([key, value]) => requestData.append(key, value));
        if (projectSelect && projectSelect.value) {
            requestData.append("project_id", projectSelect.value);
        }
        if (csrfToken) {
            requestData.append("_csrf", csrfToken);
        }

        try {
            const response = await fetch("/newsletters/resolve-recipients-preview", {
                method: "POST",
                body: requestData,
                headers: {
                    "X-Requested-With": "XMLHttpRequest",
                    ...(csrfToken ? { "X-CSRF-Token": csrfToken } : {}),
                },
            });

            if (requestId !== recipientPreviewRequestId) {
                return;
            }

            if (!response.ok) {
                recipientCountBadge.textContent = "-";
                if (sendButton) {
                    sendButton.disabled = true;
                    sendButton.title = "Empfängerzahl unbekannt";
                }
                if (recipientCountStatus) {
                    recipientCountStatus.textContent = "Vorschau nicht verfügbar";
                }
                return;
            }

            const data = await response.json();
            if (requestId !== recipientPreviewRequestId) {
                return;
            }

            applyRecipientCount(Number(data.count ?? 0));
            if (recipientCountStatus) {
                recipientCountStatus.textContent = "";
            }
        } catch (_error) {
            if (requestId !== recipientPreviewRequestId) {
                return;
            }

            recipientCountBadge.textContent = "-";
            if (sendButton) {
                sendButton.disabled = true;
                sendButton.title = "Empfängerzahl unbekannt";
            }
            if (recipientCountStatus) {
                recipientCountStatus.textContent = "Vorschau nicht verfügbar";
            }
        }
    }

    const refreshRecipientPreviewDebounced = debounce(refreshRecipientPreview, 300);

    function createSnapshot() {
        const projectId = projectSelect ? projectSelect.value : "";
        const title = titleInput ? titleInput.value : "";
        const editor = tinymce.get("content_html");
        const contentHtml = editor ? editor.getContent() : "";
        const audience = audiencePayload();

        return JSON.stringify({
            project_id: projectId,
            title: title,
            audience: audience,
            content_html: contentHtml,
        });
    }

    async function saveNewsletter(showSuccessMessage) {
        if (saveInProgress || !newsletterUpdateUrl) {
            return;
        }

        const currentSnapshot = createSnapshot();
        if (lastSavedSnapshot !== null && currentSnapshot === lastSavedSnapshot) {
            if (showSuccessMessage && isModalView && typeof window.newsletterModalCloseAndRefresh === "function") {
                window.newsletterModalCloseAndRefresh();
                return;
            }

            const feedback = saveFeedback("unchanged", showSuccessMessage);
            if (feedback) {
                showEditAlert(feedback.type, feedback.message);
            }
            return;
        }

        saveInProgress = true;
        const formData = new FormData(editForm);
        const editor = tinymce.get("content_html");
        formData.set("content_html", editor ? editor.getContent() : "");

        if (!showSuccessMessage) {
            formData.set("suppress_flash", "1");
        }

        // Der Modal-Weg schließt den Dialog nach dem Speichern und lädt die Seite neu, statt die
        // Warnung selbst anzuzeigen (siehe unten). Der Endpunkt braucht dieses Feld, um die
        // Platzhalter-Warnung dafür in die Sitzung zu legen, ohne sie auf dem klassischen
        // Seitenaufruf – der die Warnung bereits selbst über diese Antwort anzeigt – zusätzlich
        // über die Sitzung ein zweites Mal auftauchen zu lassen.
        formData.set("is_modal", isModalView ? "1" : "0");

        if (csrfToken) {
            formData.set("_csrf", csrfToken);
        }

        let data;
        try {
            const response = await fetch(newsletterUpdateUrl, {
                method: "POST",
                body: formData,
                headers: {
                    "X-Requested-With": "XMLHttpRequest",
                    ...(csrfToken ? { "X-CSRF-Token": csrfToken } : {}),
                },
            });

            if (!response.ok) {
                throw new Error(`Speichern fehlgeschlagen: HTTP ${response.status}`);
            }

            data = await response.json();
        } catch (_error) {
            const feedback = saveFeedback("failed", showSuccessMessage);
            if (feedback) {
                showEditAlert(feedback.type, feedback.message);
            }
            return;
        } finally {
            saveInProgress = false;
        }

        lastSavedSnapshot = currentSnapshot;
        // Ein Fehlerstreifen von vorhin gehört weg, sobald wieder gesichert wurde.
        clearEditAlert();

        const warnings = Array.isArray(data.warnings) ? data.warnings : [];
        const warningSignature = warnings.length > 0 ? warnings.join("|") : null;
        const isNewWarning = warningSignature !== null && warningSignature !== lastWarningSignature;
        lastWarningSignature = warningSignature;

        if (showSuccessMessage) {
            if (isModalView && typeof window.newsletterModalCloseAndRefresh === "function") {
                window.newsletterModalCloseAndRefresh();
                return;
            }

            if (warnings.length > 0) {
                showEditAlert("warning", "Newsletter gespeichert. " + warnings.join(" "));
            } else {
                showEditAlert("success", "Newsletter gespeichert");
            }
        } else if (isNewWarning) {
            showEditAlert("warning", warnings.join(" "));
        }
    }

    editForm.addEventListener("submit", function (event) {
        event.preventDefault();
        saveNewsletter(true);
    });

    // Jede Änderung an Zeilen oder Terminen zieht die Gesamtzahl nach.
    editForm.addEventListener("audience:change", refreshRecipientPreviewDebounced);
    if (eventSelect) {
        eventSelect.addEventListener("change", refreshRecipientPreviewDebounced);
    }

    if (saveDraftButton) {
        saveDraftButton.addEventListener("click", function () {
            saveNewsletter(true);
        });
    }

    // Öffnet das Vorschaufenster über dem Editor. Im klassischen Seitenaufruf erledigen das
    // die data-bs-Attribute am Knopf; im Modal-Weg gibt es sie nicht, weil das Fenster sonst
    // innerhalb des Bearbeiten-Modals läge. Wer die Vorschau schließt, steht wieder im Editor,
    // mit allen noch nicht gespeicherten Änderungen.
    function openPreviewOverlay() {
        if (!isModalView) {
            return;
        }

        const previewModal = document.getElementById("previewModal");
        if (!previewModal || !window.bootstrap || !window.bootstrap.Modal) {
            return;
        }

        if (previewModal.parentElement !== document.body) {
            document.body.appendChild(previewModal);
        }

        window.bootstrap.Modal.getOrCreateInstance(previewModal).show();
    }

    if (previewButton) {
        previewButton.addEventListener("click", function () {
            const recipientSelect = document.getElementById("preview-recipient");

            const previewFrame = document.getElementById("preview-modal-frame");
            const editor = typeof tinymce !== "undefined" ? tinymce.get("content_html") : null;

            const body = new FormData();
            body.set("title", titleInput && titleInput.value ? titleInput.value : "Ohne Titel");
            body.set("content_html", editor ? editor.getContent() : "");
            body.set("recipient_id", recipientSelect ? recipientSelect.value : "");
            if (csrfToken) {
                body.set("_csrf", csrfToken);
            }

            // Im Modal-Weg trägt der Knopf keine data-bs-Attribute, sonst läge das
            // Vorschaufenster im DOM des Bearbeiten-Modals und würde von dessen Fokusfalle und
            // Hintergrund verdeckt. Es wird deshalb einmalig an das body-Element gehängt und
            // von Hand geöffnet - der Editor bleibt darunter unangetastet stehen.
            openPreviewOverlay();

            fetch(`/newsletters/${newsletterId}/preview-render`, {
                method: "POST",
                headers: {
                    "X-Requested-With": "XMLHttpRequest",
                    ...(csrfToken ? { "X-CSRF-Token": csrfToken } : {}),
                },
                body: body
            })
                .then(function (response) {
                    return response.text().then(function (text) {
                        return { ok: response.ok, text: text };
                    });
                })
                .then(function (result) {
                    if (!previewFrame) {
                        return;
                    }

                    previewFrame.srcdoc = result.ok
                        ? result.text
                        : errorPreviewDocument(result.text);
                })
                .catch(function () {
                    if (previewFrame) {
                        previewFrame.srcdoc = errorPreviewDocument("");
                    }
                });
        });
    }

    if (sendButton) {
        sendButton.addEventListener("click", function () {
            if (!confirm("Newsletter jetzt versenden?")) {
                return;
            }

            if (!isModalView) {
                sendForm.submit();
                return;
            }

            fetch(sendForm.getAttribute("action") || "", {
                method: "POST",
                headers: {
                    "X-Requested-With": "XMLHttpRequest",
                    ...(csrfToken ? { "X-CSRF-Token": csrfToken } : {}),
                },
            }).then(async function (response) {
                if (!response.ok) {
                    alert("Fehler beim Versenden des Newsletters");
                    return;
                }

                const responseType = response.headers.get("Content-Type") || "";
                if (responseType.includes("application/json")) {
                    const payload = await response.json();
                    if (payload && payload.redirect) {
                        window.location.href = payload.redirect;
                        return;
                    }
                }

                if (typeof window.newsletterModalCloseAndRefresh === "function") {
                    window.newsletterModalCloseAndRefresh();
                    return;
                }

                window.location.reload();
            });
        });
    }

    if (saveTemplateButton) {
        saveTemplateButton.addEventListener("click", async function () {
            if (!newsletterId) {
                return;
            }

            const formData = new FormData();
            formData.set("template_name", templateNameInput ? templateNameInput.value : "");
            formData.set("template_description", templateDescriptionInput ? templateDescriptionInput.value : "");

            if (csrfToken) {
                formData.set("_csrf", csrfToken);
            }

            const response = await fetch(`/newsletters/${newsletterId}/save-as-template`, {
                method: "POST",
                body: formData,
                headers: csrfToken ? { "X-CSRF-Token": csrfToken } : {},
            });

            if (!response.ok) {
                alert("Fehler beim Speichern der Vorlage");
                return;
            }

            const modalElement = document.getElementById("saveTemplateModal");
            if (modalElement) {
                const modal = bootstrap.Modal.getInstance(modalElement);
                if (modal) {
                    modal.hide();
                }
            }
            alert("Vorlage gespeichert");
        });
    }

    const testMailButton = document.getElementById("test-mail-btn");
    if (testMailButton) {
        testMailButton.addEventListener("click", function () {
            const editor = typeof tinymce !== "undefined" ? tinymce.get("content_html") : null;
            const body = new FormData();
            body.set("title", titleInput && titleInput.value ? titleInput.value : "Ohne Titel");
            body.set("content_html", editor ? editor.getContent() : "");

            testMailButton.disabled = true;

            fetch(`/newsletters/${newsletterId}/test-mail`, {
                method: "POST",
                headers: {
                    "X-Requested-With": "XMLHttpRequest",
                    ...(csrfToken ? { "X-CSRF-Token": csrfToken } : {}),
                },
                body: body
            })
                .then(function (response) {
                    return response.json().then(function (data) {
                        return { ok: response.ok, data: data };
                    });
                })
                .then(function (result) {
                    const message = (result.data && (result.data.message || result.data.error))
                        || "Testmail konnte nicht gesendet werden.";
                    showEditAlert(result.ok ? "success" : "danger", message);
                })
                .catch(function () {
                    showEditAlert("danger", "Testmail konnte nicht gesendet werden.");
                })
                .finally(function () {
                    testMailButton.disabled = false;
                });
        });
    }

    if (newsletterId) {
        const releaseLockUrl = `/newsletters/${newsletterId}/release-lock`;
        const releaseLockData = function () {
            const data = new FormData();
            if (csrfToken) {
                data.append("_csrf", csrfToken);
            }
            return data;
        };
        // Zwei Wege, weil der eine still verloren gehen kann: Unter Last kam der Beacon beim
        // Verlassen der Bearbeiten-Seite nicht am Server an, und die Sperre blieb bis zum
        // Ablauf der Frist stehen (gemessen im vollen E2E-Lauf, Nacharbeit zu Lauf 118 - die
        // Sperre stand 70 Sekunden nach dem Lauf noch in der Datenbank). Beide Wege führen auf
        // denselben Endpunkt, und der ist einmal wie zweimal gleich: `releaseLock()` gibt nur
        // frei, was dieser Person gehört.
        const releaseLockNow = function () {
            try {
                fetch(releaseLockUrl, {
                    method: "POST",
                    headers: csrfToken ? { "X-CSRF-Token": csrfToken } : {},
                    body: releaseLockData(),
                    // Überlebt es, wenn die Seite gleich danach verschwindet.
                    keepalive: true,
                }).catch(function () {
                    // Ohne Netz bleibt nur der Ablauf der Frist auf dem Server.
                });
            } catch (_error) {
                // Kennt der Browser kein keepalive, trägt der Beacon darunter.
            }

            navigator.sendBeacon(releaseLockUrl, releaseLockData());
        };
        const releaseLockOnLeave = function () {
            navigator.sendBeacon(releaseLockUrl, releaseLockData());
        };
        window.addEventListener("pagehide", releaseLockOnLeave);

        // Mit dem Fenster endet das Bearbeiten, die Übersicht darunter bleibt oft noch lange
        // offen. Die Sperre fällt deshalb sofort und nicht erst beim Verlassen der Seite: So
        // lange wäre der Entwurf für alle anderen zu, und mit aktivem Service Worker ging die
        // späte Freigabe in Chromium verloren. Danach gibt diese Ansicht nichts mehr frei -
        // die Sperre könnte dann schon zu einem neu geöffneten Editor gehören.
        const actionModal = isModalView ? editForm.closest(".modal") : null;
        if (actionModal) {
            const releaseLockOnClose = function (event) {
                // Das Ereignis steigt auch aus Fenstern auf, die im Editor selbst liegen.
                if (event.target !== actionModal) {
                    return;
                }
                actionModal.removeEventListener("hidden.bs.modal", releaseLockOnClose);
                window.removeEventListener("pagehide", releaseLockOnLeave);

                releaseLockNow();
            };
            actionModal.addEventListener("hidden.bs.modal", releaseLockOnClose);
        }

        // Die Bearbeiten-SEITE hat kein Fenster, das sich schließen lässt - sie endet mit dem
        // Verlassen der Seite. Verlassen heißt hier: `visibilitychange` auf "hidden". Das ist
        // der letzte Zeitpunkt, an dem das Dokument noch vollständig lebt und eine Anfrage
        // normal hinausgeht; `pagehide` kommt erst beim Abbau, und genau dort geht die
        // Freigabe unter Last verloren.
        //
        // "Verborgen" meint aber auch einen Tab-Wechsel. Wer zurückkommt, bekommt die Sperre
        // deshalb wieder - über denselben Endpunkt, der sie ohnehin alle zehn Minuten neu
        // setzt. Hat in der Zwischenzeit jemand anderes übernommen, antwortet er mit 409, und
        // der Abgleich weiter unten meldet es wie bisher. Das ist die gewollte Lesart: Wer
        // nicht hinsieht, bearbeitet nicht.
        //
        // Eine Schonfrist, die die Sperre über das Verbergen hinaus hielte, stand in Lauf 119
        // zur Entscheidung und ist gemessen gescheitert: Sie hieße, dass eine Sperre die Seite
        // überlebt, und dann bleibt als Freigabe beim Weggehen nur der Abbau des Dokuments -
        // der Weg, der unter Last verloren geht. Vier von sechs vollen E2E-Läufen fielen
        // darüber, der Bestand davor und danach nicht. Was vom Tab-Wechsel bleibt, fängt
        // stattdessen das Speichern weiter unten ab.
        if (!isModalView) {
            document.addEventListener("visibilitychange", function () {
                if (!document.body.contains(editForm)) {
                    return;
                }

                if (document.visibilityState === "hidden") {
                    releaseLockNow();
                    return;
                }

                renewLock();
            });
        }

        // Die Sperre läuft serverseitig nach 30 Minuten ab. Ohne dieses
        // Verlängern verliert sie, wer länger als die Frist schreibt, ohne zu
        // speichern - und jemand anderes kann den Entwurf übernehmen.
        function renewLock() {
            const renewData = new FormData();
            if (csrfToken) {
                renewData.append("_csrf", csrfToken);
            }

            fetch(`/newsletters/${newsletterId}/renew-lock`, {
                method: "POST",
                headers: csrfToken ? { "X-CSRF-Token": csrfToken } : {},
                body: renewData,
            }).catch(function () {
                // Ein misslungenes Verlängern bleibt still: Der Abgleich weiter
                // unten meldet ohnehin, sobald jemand anderes übernommen hat.
            });
        }

        const renewIntervalId = setInterval(function () {
            const formStillInDocument = document.body.contains(editForm);
            if (!formStillInDocument) {
                clearInterval(renewIntervalId);
            }

            if (!shouldRenewLock(document.visibilityState, formStillInDocument)) {
                return;
            }

            renewLock();
        }, 600000);
        editingIntervals.push(renewIntervalId);

        const lockIntervalId = setInterval(async function () {
            if (!document.body.contains(editForm)) {
                clearInterval(lockIntervalId);
                return;
            }

            const response = await fetch(`/newsletters/${newsletterId}/check-lock`);
            if (!response.ok) {
                return;
            }

            const data = await response.json();
            if (!data.locked || data.is_me) {
                return;
            }

            const action = takeoverAction(hasUnsavedChanges(createSnapshot(), lastSavedSnapshot), isModalView);

            if (action === "keep") {
                // Hier endet das Bearbeiten: Weiterschreiben ließe sich ohnehin nicht mehr
                // speichern. Die Intervalle werden still, der Text bleibt stehen.
                stopEditingIntervals();
                showTakeoverNotice(data.locked_by_user);

                return;
            }

            alert(`Newsletter wird jetzt von ${data.locked_by_user} bearbeitet`);
            if (action === "close" && typeof window.newsletterModalCloseAndRefresh === "function") {
                window.newsletterModalCloseAndRefresh();
                return;
            }

            window.location.reload();
        }, 30000);
        editingIntervals.push(lockIntervalId);
    }

    // Setzt den Anfangszustand (u. a. die Versenden-Sperre ohne Empfänger).
    // Wird unten direkt aufgerufen, damit es auch im Modal-Workflow greift –
    // dort injiziert newsletters.js dieses Skript dynamisch NACH dem
    // load-Ereignis, weshalb ein reiner load-Listener dort nie ausgelöst
    // würde. Im klassischen Seitenaufruf, wo das Dokument beim Ausführen
    // dieses Scripts noch lädt, hängt sich runInitialSync() zusätzlich an
    // load, damit sie auch dort sicher zum Zug kommt. Der Ausführungs-Schutz
    // verhindert, dass beide Wege doppelt initialisieren.
    let initialSyncDone = false;

    function runInitialSync() {
        if (initialSyncDone) {
            return;
        }
        initialSyncDone = true;

        applyRecipientCount(Number(recipientCountBadge ? recipientCountBadge.textContent : 0));
        refreshRecipientPreviewDebounced();
        lastSavedSnapshot = createSnapshot();
    }

    if (document.readyState !== "complete") {
        window.addEventListener("load", runInitialSync);
    }

    const saveIntervalId = setInterval(function () {
        if (!document.body.contains(editForm)) {
            clearInterval(saveIntervalId);
            return;
        }

        // Ohne Sperre weist update() mit 403 ab, und bis Lauf 119 blieb das stumm: Der
        // verborgene Tab schickte alle 30 Sekunden eine Anfrage, die abgewiesen wurde, ohne
        // dass es jemand sah. Gewartet wird deshalb, bis die Seite wieder sichtbar ist - die
        // Rückkehr holt die Sperre zurück, der nächste Durchlauf sichert. Misslingt es dann
        // immer noch, sagt es der Streifen (siehe saveFeedback oben).
        if (lockGivenUpWhileHidden()) {
            return;
        }

        saveNewsletter(false);
    }, 30000);
    editingIntervals.push(saveIntervalId);

    runInitialSync();
}

if (typeof module !== "undefined" && module.exports) {
    module.exports = {
        saveFeedback: saveFeedback,
        shouldRenewLock: shouldRenewLock,
        hasUnsavedChanges: hasUnsavedChanges,
        takeoverAction: takeoverAction,
    };
} else if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", initNewsletterEdit);
} else {
    initNewsletterEdit();
}
