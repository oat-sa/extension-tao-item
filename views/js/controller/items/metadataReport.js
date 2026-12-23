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
                input.addEventListener('wheel', event => {
                    if (document.activeElement === input) {
                        event.preventDefault();
                    }
                }, { passive: false });
                const controls = document.createElement('span');
                controls.className = 'item-metadata-report__target-stepper';
                controls.append(input);
                quantity.append(controls);
                for (const [direction, buttonLabel, step] of [
                    ['up', __('Increase target for %s', label), () => input.stepUp()],
                    ['down', __('Decrease target for %s', label), () => input.stepDown()]
                ]) {
                    const button = document.createElement('button');
                    const icon = document.createElement('span');
                    button.type = 'button';
                    button.dataset.targetStep = direction;
                    button.setAttribute('aria-label', buttonLabel);
                    icon.className = `icon-${direction}`;
                    icon.setAttribute('aria-hidden', 'true');
                    button.append(icon);
                    button.onclick = () => {
                        step();
                        input.dispatchEvent(new Event('input', { bubbles: true }));
                    };
                    controls.append(button);
                }
            } else {
                quantity.textContent = target ?? '–';
            }
        }
    }

    function renderReport(snapshot, { rows, columns, cells, total, generatedAt }) {
        const label = value => value.label ?? __('No value');
        const missingRows = rows.values.at(-1).actual;
        const missingColumns = columns?.values.at(-1).actual ?? 0;
        const missingBoth = columns ? cells.at(-1).at(-1) : 0;
        const noMatches = missingRows + (missingColumns - missingBoth);
        const matching = total - noMatches;
        const rowValues = rows.values.filter(value => value.label !== null || (columns && value.actual > 0));
        const columnValues = columns?.values.filter(value => value.label !== null || value.actual > 0) ?? [];
        const hasRowTargets = rows.values.some(value => value.target !== null);
        const hasColumnTargets = columnValues.some(value => value.target !== null);
        const table = document.createElement('table');

        function appendGap(cell, { target, actual }) {
            if (target === null) {
                cell.textContent = '–';
                return;
            }
            const gap = target - actual;
            cell.textContent = gap > 0 ? `+${gap}` : gap;
            cell.classList.toggle('is-surplus', gap < 0);
            cell.classList.toggle('is-shortfall', gap > 0);
        }

        const appendRow = (section, heading, numbers) => {
            const row = section.insertRow();
            const header = document.createElement('th');
            header.scope = 'row';
            header.textContent = heading;
            row.append(header);
            numbers.forEach(value => {
                row.insertCell().textContent = value ?? '–';
            });
            return row;
        };

        const header = table.createTHead().insertRow();
        const dimensionHeading = columns ? __('%s / %s', rows.label, columns.label) : rows.label;
        const actualHeading = columns ? __('Total') : __('Existing items');
        const plannedHeadings = hasRowTargets ? [__('Target set'), __('Gap')] : [];
        [dimensionHeading, ...columnValues.map(label), actualHeading, ...plannedHeadings].forEach(value => {
            const cell = document.createElement('th');
            cell.scope = 'col';
            cell.textContent = value;
            header.append(cell);
        });

        const body = table.createTBody();
        rowValues.forEach((value, row) => {
            const result = appendRow(body, label(value), [...cells[row].slice(0, columnValues.length), value.actual]);
            if (columns) {
                result.cells[columnValues.length + 1].classList.add('item-metadata-report__total');
            }
            if (hasRowTargets) {
                result.insertCell().textContent = value.target ?? '–';
                appendGap(result.insertCell(), value);
            }
        });

        const footer = table.createTFoot();
        const trailingColumns = hasRowTargets ? 3 : 1;
        const totals = appendRow(footer, __('Total'), [...columnValues.map(value => value.actual), total]);
        totals.classList.add('item-metadata-report__total');
        if (hasRowTargets) {
            totals.insertCell().colSpan = 2;
        }
        if (hasColumnTargets) {
            const targets = appendRow(footer, __('Target set'), columnValues.map(value => value.target));
            const gaps = appendRow(footer, __('Gap'), []);
            targets.classList.add('item-metadata-report__column-targets');
            gaps.classList.add('item-metadata-report__column-gaps');
            columnValues.forEach(value => appendGap(gaps.insertCell(), value));
            targets.insertCell().colSpan = trailingColumns;
            gaps.insertCell().colSpan = trailingColumns;
        }
        if (noMatches > 0) {
            const unmatched = appendRow(footer, __('No matches'), [noMatches]);
            unmatched.cells[1].colSpan = columnValues.length + trailingColumns;
        }

        const summary = __('%s · %s · Run at %s',
            columns ? __('%s × %s', rows.label, columns.label) : rows.label,
            __.p('%s matching item', '%s matching items', matching),
            new Date(generatedAt).toLocaleString()
        );
        snapshot.querySelector('table').replaceChildren(...table.children);
        snapshot.querySelector('#metadata-report-summary').textContent = summary;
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
            const generate = form.querySelector('[data-generate-report]');
            const report = form.closest('.item-metadata-report').querySelector('.item-metadata-report__result');
            const reportStatus = report.querySelector('[data-report-status]');
            const snapshot = report.querySelector('[data-report-snapshot]');
            const stale = snapshot.querySelector('[data-report-stale]');
            const axes = { rows, columns };
            const plans = JSON.parse(form.dataset.targetPlans);
            const panels = [...form.querySelectorAll('[data-target-axis]')];
            let editor = null;
            let saving = false;
            let generating = false;

            function updateAxes() {
                for (const option of rows.options) {
                    option.disabled = option.value !== '' && option.value === columns.value;
                }
                for (const option of columns.options) {
                    option.disabled = option.value !== '' && option.value === rows.value;
                }
                const locked = saving || generating || editor !== null;
                rows.disabled = locked || rows.options.length === 1;
                columns.disabled = locked || columns.options.length === 1;
                swap.disabled = locked || !rows.value || !columns.value;
                generate.disabled = locked || !rows.value;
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
                for (const control of editor.querySelectorAll('input, [data-target-step]')) {
                    control.disabled = saving;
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
                    markReportStale();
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

            function markReportStale() {
                stale.hidden = snapshot.hidden;
            }

            function selectionChanged() {
                markReportStale();
                refreshSelection();
            }

            rows.onchange = selectionChanged;
            columns.onchange = selectionChanged;
            swap.onclick = () => {
                const previousRows = rows.value;
                rows.value = columns.value;
                columns.value = previousRows;
                selectionChanged();
            };
            generate.onclick = async () => {
                generating = true;
                updateAxes();
                report.querySelector('h2').hidden = false;
                reportStatus.textContent = __('Generating report…');
                try {
                    const { data } = await request({
                        url: form.action,
                        method: 'POST',
                        data: {
                            classUri: form.dataset.folderUri,
                            generateReport: '1',
                            rows: rows.value,
                            columns: columns.value
                        }
                    });
                    renderReport(snapshot, data);
                    snapshot.hidden = false;
                    stale.hidden = true;
                    reportStatus.textContent = '';
                } catch (error) {
                    reportStatus.textContent = error?.response?.message || __('Unable to generate the report.');
                } finally {
                    generating = false;
                    updateAxes();
                }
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
