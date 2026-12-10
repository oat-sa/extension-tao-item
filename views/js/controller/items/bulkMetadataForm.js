/*
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; under version 2
 * of the License (non-upgradable).
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software Foundation,
 * Inc., 31 Milk St # 960789 Boston, MA 02196 USA
 *
 * Copyright (c) 2026 (original work) Open Assessment Technologies SA;
 */
define(['jquery', 'i18n', 'core/request', 'ui/feedback', 'ui/dialog/alert', 'util/url'], function (
    $,
    __,
    request,
    feedback,
    alertDialog,
    urlUtil
) {
    'use strict';

    const validationDelay = 250;
    const initialized = new WeakSet();

    function showTaskResult(task) {
        const [summary, ...details] = task.report || [];
        if (!summary) {
            feedback().info(__('Metadata update queued. View progress in Task Queue.'));
            return;
        }

        const report = [summary, ...details];
        const severity = ['error', 'warning'].find(type => report.some(message => message.type === type)) || 'success';
        feedback()[severity](summary.message, { encodeHtml: true });

        if (details.length && severity !== 'success') {
            const $list = $('<ul>');
            details.forEach(detail => $list.append($('<li>').text(detail.message)));
            alertDialog($('<div>').append($('<p>').text(summary.message), $list).html());
        }
    }

    function renderMessage(element, message) {
        element.textContent = message || '';
        element.hidden = !message;
    }

    const getAction = field => field.querySelector('[data-bulk-operation]:checked').value;
    const getFieldInput = field => $(field.querySelector('[data-bulk-value]')).find(':input').serializeArray();

    function replaceOptions(select, options, value) {
        select.replaceChildren(...options);
        if (options.some(option => option.value === value)) {
            select.value = value;
        }
    }

    return function initialize(form, uiForm) {
        if (initialized.has(form)) {
            return;
        }
        initialized.add(form);

        const $form = $(form);
        const fields = Array.from(form.querySelectorAll('[data-bulk-property]'));
        const propertyUris = new Set(fields.map(field => field.dataset.bulkProperty));
        const fieldsByName = new Map(fields.map(field => [field.dataset.bulkName, field]));
        const dependentLists = fields.flatMap(field => {
            const select = field.querySelector('select[data-depends-on-property]');
            const parent = select && fieldsByName.get(select.dataset.dependsOnProperty);
            return parent ? [{
                field,
                parent,
                select,
                initial: Array.from(select.options, option => option.cloneNode(true)),
                signature: null,
                version: 0,
                pending: false,
                error: null,
            }] : [];
        });
        const apply = form.querySelector('[data-bulk-apply]');
        const cancel = form.querySelector('[data-bulk-cancel]');
        const formError = form.querySelector('[data-bulk-form-error]');
        const { validateUrl, applyUrl } = form.dataset;
        const ids = JSON.parse(form.dataset.selection);
        const editors = [];
        let revision = 0;
        let timer;
        let pendingValidation = null;
        let validated = null;
        let submitting = false;
        let destroyed = false;

        const isActive = () => !destroyed && form.isConnected;
        const post = (url, changes) => request({
            url,
            method: 'POST',
            contentType: 'application/json; charset=UTF-8',
            data: JSON.stringify({ ids, changes }),
            background: true,
        });

        function renderErrors(errors = {}, fallback = '') {
            fields.forEach(field => {
                renderMessage(
                    field.querySelector('[data-bulk-field-error]'),
                    errors[field.dataset.bulkProperty]
                );
            });
            const formMessages = Object.entries(errors)
                .filter(([propertyUri]) => !propertyUris.has(propertyUri))
                .map(([, message]) => message);
            renderMessage(formError, formMessages.join(' ') || (!Object.keys(errors).length ? fallback : ''));
        }

        function getDraft() {
            const changes = [];
            const missing = {};
            editors.forEach(editor => {
                if (editor.status === 'ready') {
                    editor.updateElement();
                }
            });

            fields.forEach(field => {
                const action = getAction(field);
                if (action === 'leave') {
                    return;
                }

                const propertyUri = field.dataset.bulkProperty;
                const change = { propertyUri, action };
                if (action === 'set') {
                    change.input = getFieldInput(field);
                    if (!change.input.some(input => input.value.trim() !== '')) {
                        missing[propertyUri] = __('Enter or select a value.');
                    }
                }
                changes.push(change);
            });

            return { changes, missing };
        }

        function updateDependentLists() {
            dependentLists.forEach(dependent => {
                const { parent, select, initial } = dependent;
                const action = getAction(parent);
                const values = action === 'set'
                    ? getFieldInput(parent).flatMap(input => input.value.split(',')).filter(value => value.trim())
                    : [];
                const signature = JSON.stringify([action, values]);
                if (dependent.signature === signature) {
                    return;
                }

                dependent.signature = signature;
                const version = ++dependent.version;
                dependent.error = null;
                dependent.pending = values.length > 0;
                select.disabled = dependent.pending;
                const value = select.value;
                if (!dependent.pending) {
                    const options = action === 'leave' ? initial : initial.filter(option => !option.value.trim());
                    replaceOptions(select, options.map(option => option.cloneNode(true)), value);
                    return;
                }

                request({
                    url: urlUtil.route('get', 'PropertyValues', 'tao'),
                    data: { propertyUri: select.name, parentListValues: values },
                    background: true,
                    noToken: true,
                }).then(response => {
                    if (isActive() && dependent.version === version) {
                        const options = response.data.map(option => new Option(option.label, option.uri));
                        replaceOptions(select, [new Option('', ' '), ...options], value);
                    }
                }).catch(() => {
                    if (isActive() && dependent.version === version) {
                        dependent.signature = null;
                        replaceOptions(select, [new Option('', ' ')], '');
                        dependent.error = __('Unable to load valid choices for this property.');
                    }
                }).finally(() => {
                    if (isActive() && dependent.version === version) {
                        dependent.pending = false;
                        select.disabled = false;
                        updateDependentLists();
                        scheduleValidation();
                    }
                });
            });
        }

        function scheduleValidation() {
            if (!isActive() || submitting) {
                return;
            }

            const { changes, missing } = getDraft();
            const signature = JSON.stringify(changes);
            if (signature === validated || signature === pendingValidation) {
                return;
            }

            const requestRevision = ++revision;
            clearTimeout(timer);
            pendingValidation = null;
            validated = null;
            apply.disabled = true;

            const changedLists = dependentLists.filter(dependent => getAction(dependent.field) === 'set');
            if (changedLists.some(dependent => dependent.pending)) {
                renderErrors();
                return;
            }
            changedLists.forEach(dependent => {
                if (dependent.error) {
                    missing[dependent.field.dataset.bulkProperty] = dependent.error;
                }
            });
            renderErrors(missing);
            if (!changes.length || Object.keys(missing).length) {
                return;
            }

            pendingValidation = signature;
            timer = setTimeout(async () => {
                try {
                    const { success, errors = {}, message, errorMessage } = await post(validateUrl, changes);
                    if (isActive() && requestRevision === revision) {
                        if (success && !Object.keys(errors).length) {
                            renderErrors();
                            validated = signature;
                            apply.disabled = false;
                        } else {
                            renderErrors(errors, errorMessage || message || __('Unable to validate metadata changes.'));
                        }
                    }
                } catch (error) {
                    if (isActive() && requestRevision === revision) {
                        renderErrors(error.response?.errors, __('Unable to validate metadata changes.'));
                    }
                } finally {
                    if (requestRevision === revision) {
                        pendingValidation = null;
                    }
                }
            }, validationDelay);
        }

        function setSubmitting(state) {
            submitting = state;
            cancel.disabled = state;
            apply.disabled = state || !validated;
            fields.forEach(field => {
                field.disabled = state;
            });
            editors.forEach(editor => {
                if (editor.status === 'ready') {
                    editor.setReadOnly(state);
                }
            });
            form.setAttribute('aria-busy', String(state));
        }

        function dispatch(name, detail) {
            form.dispatchEvent(new CustomEvent(name, { bubbles: true, detail }));
        }

        function destroy() {
            if (destroyed) {
                return;
            }
            destroyed = true;
            clearTimeout(timer);
            $form.off('.bulkMetadata');
            $(cancel).off('.bulkMetadata');
            editors.forEach(editor => {
                if (uiForm.htmlEditors[editor.name] === editor) {
                    editor.destroy(true);
                    delete uiForm.htmlEditors[editor.name];
                }
            });
        }

        $form.on('input.bulkMetadata change.bulkMetadata', ':input', function (event) {
            if (this.hasAttribute('data-bulk-operation')) {
                if (event.type !== 'change') {
                    return;
                }
                const editor = this.closest('[data-bulk-property]').querySelector('[data-bulk-value]');
                if (editor) {
                    editor.hidden = this.value !== 'set';
                    editor.disabled = editor.hidden;
                }
            }
            updateDependentLists();
            scheduleValidation();
        });
        $(cancel).on('click.bulkMetadata', () => {
            if (!submitting) {
                dispatch('bulkmetadatacancel');
                destroy();
            }
        });
        form.addEventListener('bulkmetadatadestroy', destroy, { once: true });

        $form.on('submit.bulkMetadata', async event => {
            event.preventDefault();
            event.stopPropagation();
            if (!isActive() || apply.disabled || submitting) {
                return;
            }
            const { changes } = getDraft();
            if (validated !== JSON.stringify(changes)) {
                scheduleValidation();
                return;
            }

            setSubmitting(true);
            let response;
            try {
                response = await post(applyUrl, changes);
            } catch (error) {
                handleApplyError(error.response);
                return;
            }

            if (response?.success && response.data?.task) {
                if (isActive()) {
                    dispatch('bulkmetadataaccepted', response.data.task);
                    destroy();
                }
                showTaskResult(response.data.task);
            } else {
                handleApplyError(response);
            }
        });

        function handleApplyError(response) {
            if (!isActive()) {
                feedback().error(__('Unable to apply metadata changes.'));
                return;
            }
            const errors = response?.errors || {};
            if (Object.keys(errors).length) {
                validated = null;
            }
            renderErrors(errors, response?.errorMessage || response?.message || __('Unable to apply metadata changes.'));
            setSubmitting(false);
        }

        const htmlFields = Array.from(form.querySelectorAll('.html-area'));
        htmlFields.forEach(field => {
            field.id = `bulk-metadata-${field.id}`;
        });
        uiForm.initPropertyWidgets(form);
        htmlFields.forEach(field => {
            const editor = uiForm.htmlEditors[field.id];
            if (editor) {
                editors.push(editor);
                editor.on('change', scheduleValidation);
            }
        });
    };
});
