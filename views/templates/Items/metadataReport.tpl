<?php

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

use oat\tao\helpers\Template;
use oat\taoItems\model\report\MetadataReportTargets;

$count = (int) get_data('itemCount');
$axisProperties = get_data('axisProperties');
$layout = get_data('layout');
$canWrite = get_data('canSaveLayout');
$targetPlans = json_encode(get_data('targetPlans'), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
$targetHelp = __(
    'Targets are shared planning counts for this folder. Use them to compare planned and actual item counts.'
);
$itemCount = $count === 1 ? __('1 item') : __('%s items', $count);
$scope = __(
    '%1$s in %2$s (including child classes)',
    '<strong>' . _dh($itemCount) . '</strong>',
    _dh(get_data('folderLabel'))
);
?>

<link rel="stylesheet" href="<?= Template::css('metadata-report.css', 'taoItems') ?>" />
<div class="main-container item-metadata-report">
    <div class="item-metadata-report__configuration">
        <h2 id="metadata-report-title"><?= __('Generate report') ?></h2>
        <p><?= $scope ?></p>
        <form class="item-metadata-report__form" aria-labelledby="metadata-report-title"
            action="<?= _dh(_url('metadataReport', 'Items', 'taoItems')) ?>" method="post"
            data-folder-uri="<?= _dh(get_data('folderUri')) ?>"
            data-target-plans="<?= _dh($targetPlans) ?>"
            data-max-target="<?= MetadataReportTargets::MAX_QUANTITY ?>">
            <?php if ($axisProperties === []): ?>
                <p id="metadata-report-no-properties"><?= __('No List properties are available for this folder.') ?></p>
            <?php endif; ?>
            <?php foreach (['rows' => __('Rows'), 'columns' => __('Columns')] as $axis => $label): ?>
                <?php if ($axis === 'columns'): ?>
                    <div class="item-metadata-report__swap">
                        <button
                            type="button"
                            class="btn-secondary small"
                            aria-label="<?= _dh(__('Swap rows and columns')) ?>"
                            disabled
                        >⇵</button>
                    </div>
                <?php endif; ?>
                <label for="metadata-report-<?= $axis ?>">
                    <?= _dh($label) ?><?= $axis === 'rows' ? ' <span aria-hidden="true">*</span>' : '' ?>
                </label>
                <div class="item-metadata-report__axis">
                    <span class="icon-<?= $axis === 'rows' ? 'row' : 'column' ?>" aria-hidden="true"></span>
                    <select id="metadata-report-<?= $axis ?>"<?= $axis === 'rows' ? ' required' : '' ?>
                        <?= $axisProperties === [] ? 'disabled aria-describedby="metadata-report-no-properties"' : '' ?>>
                        <option value=""><?= __('Select property') ?></option>
                        <?php foreach ($axisProperties as $uri => $property): ?>
                            <option value="<?= _dh($uri) ?>"<?= $layout[$axis] === $uri ? ' selected' : '' ?>>
                                <?= _dh($property['label']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <section class="item-metadata-report__targets" data-target-axis="<?= $axis ?>"
                    aria-label="<?= _dh(__('%s targets', $label)) ?>" hidden>
                    <header class="item-metadata-report__target-header">
                        <?php if ($canWrite): ?>
                            <button type="button" class="btn-secondary small" data-set-targets>
                                <?= __('Set targets') ?> <span class="icon-target" aria-hidden="true"></span>
                            </button>
                            <strong data-target-editor-title hidden><?= __('Set targets') ?></strong>
                        <?php endif; ?>
                        <strong data-target-title hidden><?= __('Targets') ?></strong>
                        <details class="item-metadata-report__target-help">
                            <summary aria-label="<?= _dh(__('About production targets')) ?>">
                                <span class="icon-help" aria-hidden="true"></span>
                            </summary>
                            <p><?= _dh($targetHelp) ?></p>
                        </details>
                        <?php if ($canWrite): ?>
                            <div class="item-metadata-report__target-tools" data-target-tools hidden>
                                <button type="button" class="btn-secondary small" title="<?= _dh(__('Edit targets')) ?>"
                                    aria-label="<?= _dh(__('Edit targets')) ?>" data-edit-targets>
                                    <span class="icon-edit" aria-hidden="true"></span>
                                </button>
                                <button type="button" class="btn-secondary small" title="<?= _dh(__('Delete targets')) ?>"
                                    aria-label="<?= _dh(__('Delete targets')) ?>" data-delete-targets>
                                    <span class="icon-bin" aria-hidden="true"></span>
                                </button>
                            </div>
                        <?php endif; ?>
                    </header>
                    <table class="item-metadata-report__target-table" hidden>
                        <thead>
                            <tr>
                                <th scope="col"><?= __('Property value') ?></th>
                                <th scope="col"><?= __('Target (n° of items)') ?></th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                    <?php if ($canWrite): ?>
                        <div class="item-metadata-report__target-footer" data-target-footer hidden>
                            <p data-target-error role="alert" hidden><?= __('Enter a non-negative whole number.') ?></p>
                            <button type="button" class="btn-secondary small" data-cancel-targets><?= __('Cancel') ?></button>
                            <button type="button" class="btn-info small" data-save-targets disabled>
                                <span class="icon-save" aria-hidden="true"></span> <?= __('Save targets') ?>
                            </button>
                        </div>
                    <?php endif; ?>
                </section>
            <?php endforeach; ?>

            <a class="item-metadata-report__filters" role="button" aria-disabled="true">
                <span class="icon-add" aria-hidden="true"></span>
                <?= __('add filters') ?>
            </a>
            <div class="item-metadata-report__actions">
                <?php if ($canWrite): ?>
                    <button type="submit" class="btn-secondary small" disabled><?= __('Save layout') ?></button>
                <?php endif; ?>
                <button type="button" class="btn-info small" data-generate-report disabled>
                    <?= __('Generate report') ?> <span class="icon-right r" aria-hidden="true"></span>
                </button>
            </div>
        </form>
    </div>
    <section class="item-metadata-report__result" aria-labelledby="metadata-report-result-title">
        <h2 id="metadata-report-result-title" hidden><?= __('Report') ?></h2>
        <p data-report-status role="status"></p>
        <div data-report-snapshot hidden>
            <p class="item-metadata-report__stale" data-report-stale role="status" hidden>
                <span class="icon-warning" aria-hidden="true"></span>
                <?= __('Report configuration has changed, generate another report to see the updates.') ?>
            </p>
            <p id="metadata-report-summary" role="status"></p>
            <div class="item-metadata-report__result-scroll">
                <table class="item-metadata-report__result-table" aria-labelledby="metadata-report-result-title"
                    aria-describedby="metadata-report-summary"></table>
            </div>
        </div>
    </section>
</div>
