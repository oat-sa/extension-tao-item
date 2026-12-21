/**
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
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 31 Milk St # 960789 Boston, MA 02196 USA.
 * Copyright (c) 2026 (original work) Open Assessment Technologies SA.
 */
define(['i18n', 'core/request', 'ui/feedback'], function (__, request, feedback) {
    'use strict';

    function renderTargetRows(body, plan, editing, maxTarget) {
        body.replaceChildren();
        for (const { uri, label, target } of plan) {
            const row = body.insertRow();
            row.insertCell().textContent = label;
            const quantity = row.insertCell();
            if (editing) {
                const input = document.createElement('input');
                input.type = 'number';
                input.min = '0';
                input.max = maxTarget;
                input.step = '1';
                input.placeholder = '–';
                input.defaultValue = target ?? '';
                input.dataset.targetValue = uri;
                input.setAttribute('aria-label', label);
                quantity.append(input);
            } else {
                quantity.textContent = target ?? '–';
            }
        }
    }

    return {
        start() {
            const form = document.querySelector('.item-metadata-report__form');
            if (!form) {
                return;
            }

            const rows = form.querySelector('#metadata-report-rows');
            const columns = form.querySelector('#metadata-report-columns');
            const swap = form.querySelector('.item-metadata-report__swap button');
            const save = form.querySelector('button[type="submit"]');
            const axes = { rows, columns };
            const plans = JSON.parse(form.dataset.targetPlans);
            const panels = [...form.querySelectorAll('[data-target-axis]')];
            let editor = null;
            let saving = false;

            function updateAxes() {
                for (const option of rows.options) {
                    option.disabled = option.value !== '' && option.value === columns.value;
                }
                for (const option of columns.options) {
                    option.disabled = option.value !== '' && option.value === rows.value;
                }
                const locked = saving || editor !== null;
                rows.disabled = locked || rows.options.length === 1;
                columns.disabled = locked || columns.options.length === 1;
                swap.disabled = locked || !rows.value || !columns.value;
                if (save) {
                    save.disabled = locked || !rows.value;
                }
                for (const button of form.querySelectorAll(
                    '[data-set-targets], [data-edit-targets], [data-delete-targets]'
                )) {
                    button.disabled = locked;
                }
            }

            function renderTargets(panel) {
                const plan = plans[axes[panel.dataset.targetAxis].value] || [];
                const hasTargets = plan.some(value => value.target !== null);
                const editing = editor === panel;
                const showCard = editing || hasTargets;
                const table = panel.querySelector('table');

                panel.hidden = !hasTargets && (!save || !plan.length);
                panel.classList.toggle('item-metadata-report__targets--card', showCard);
                panel.querySelector('[data-target-title]').hidden = !hasTargets || editing;
                panel.querySelector('details').open = false;
                table.hidden = !showCard;
                renderTargetRows(table.tBodies[0], showCard ? plan : [], editing, form.dataset.maxTarget);
                if (save) {
                    panel.querySelector('[data-set-targets]').hidden = showCard;
                    panel.querySelector('[data-target-tools]').hidden = !hasTargets || editing;
                    panel.querySelector('[data-target-editor-title]').hidden = !editing;
                    panel.querySelector('[data-target-footer]').hidden = !editing;
                    panel.querySelector('[data-target-error]').hidden = true;
                    panel.querySelector('[data-save-targets]').disabled = true;
                }
            }

            function updateEditor() {
                const inputs = [...editor.querySelectorAll('input')];
                const invalid = inputs.some(input =>
                    !input.validity.valid || (input.value !== '' && !/^\d+$/.test(input.value))
                );
                const changed = inputs.some(input => input.value !== input.defaultValue);
                editor.querySelector('[data-target-error]').hidden = !invalid;
                editor.querySelector('[data-save-targets]').disabled = saving || invalid || !changed;
                editor.querySelector('[data-cancel-targets]').disabled = saving;
                for (const input of inputs) {
                    input.disabled = saving;
                }
            }

            function closeEditor(panel) {
                editor = null;
                updateAxes();
                renderTargets(panel);
                const setTargets = panel.querySelector('[data-set-targets]');
                (setTargets.hidden ? panel.querySelector('[data-edit-targets]') : setTargets).focus();
            }

            async function saveTargets(panel, clear) {
                const property = axes[panel.dataset.targetAxis].value;
                const quantities = clear
                    ? {}
                    : Object.fromEntries([...panel.querySelectorAll('input')].map(input => [
                        input.dataset.targetValue, input.value
                    ]));

                saving = true;
                updateAxes();
                if (editor) {
                    updateEditor();
                }
                try {
                    await request({
                        url: form.action,
                        method: 'POST',
                        data: {
                            classUri: form.dataset.folderUri,
                            saveTargets: '1',
                            property,
                            targets: JSON.stringify(quantities)
                        }
                    });
                    for (const value of plans[property]) {
                        const quantity = quantities[value.uri] ?? '';
                        value.target = quantity === '' ? null : Number(quantity);
                    }
                    feedback().success(clear ? __('Targets deleted.') : __('Targets saved.'));
                } catch {
                    feedback().error(clear ? __('Unable to delete targets.') : __('Unable to save targets.'));
                    return;
                } finally {
                    saving = false;
                    updateAxes();
                    if (editor) {
                        updateEditor();
                    }
                }
                closeEditor(panel);
            }

            for (const panel of save ? panels : []) {
                const openEditor = () => {
                    editor = panel;
                    renderTargets(panel);
                    updateAxes();
                    updateEditor();
                    panel.querySelector('input').focus();
                };
                panel.querySelector('[data-set-targets]').onclick = openEditor;
                panel.querySelector('[data-edit-targets]').onclick = openEditor;
                panel.querySelector('[data-delete-targets]').onclick = () => saveTargets(panel, true);
                panel.querySelector('[data-save-targets]').onclick = () => saveTargets(panel, false);
                panel.querySelector('[data-cancel-targets]').onclick = () => closeEditor(panel);
                panel.oninput = updateEditor;
            }

            function refreshSelection() {
                updateAxes();
                panels.forEach(renderTargets);
            }

            rows.onchange = refreshSelection;
            columns.onchange = refreshSelection;
            swap.onclick = () => {
                const previousRows = rows.value;
                rows.value = columns.value;
                columns.value = previousRows;
                refreshSelection();
            };
            form.onsubmit = async event => {
                event.preventDefault();
                if (!save || save.disabled) {
                    return;
                }

                saving = true;
                updateAxes();
                try {
                    await request({
                        url: form.action,
                        method: 'POST',
                        data: {
                            classUri: form.dataset.folderUri,
                            saveLayout: '1',
                            rows: rows.value,
                            columns: columns.value
                        }
                    });
                    feedback().success(__('Report layout saved.'));
                } catch {
                    feedback().error(__('Unable to save the report layout.'));
                } finally {
                    saving = false;
                    updateAxes();
                }
            };
            refreshSelection();
        }
    };
});
