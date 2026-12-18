<div class="form-content bulk-metadata-form">
    <p class="bulk-metadata-selection"><?=_dh(
        get_data('classCount') === 1
            ? __('%d items in %s', get_data('itemCount'), get_data('classLabel'))
            : __('%d items across %d classes', get_data('itemCount'), get_data('classCount'))
    )?></p>
    <div class="xhtml_form">
        <form id="bulk-metadata-form"
              method="post"
              novalidate
              data-property-widgets-managed
              data-selection="<?=_dh(json_encode(get_data('selection'), JSON_THROW_ON_ERROR))?>"
              data-validate-url="<?=_dh(_url('validateBulkMetadata', 'Items', 'taoItems'))?>"
              data-apply-url="<?=_dh(_url('applyBulkMetadata', 'Items', 'taoItems'))?>">
            <?php if (!get_data('fields')) : ?>
                <p><?=_dh(__('No editable metadata properties are shared by the selected items.'))?></p>
            <?php endif; ?>
            <?php foreach (get_data('fields') as $propertyUri => $field) :
                $control = $field['control'];
                $name = $control->getName();
                $captionId = _dh($name . '_caption');
                $canSet = $field['canSet'] ?? true;
                $actions = ['leave' => __('Leave unchanged'), 'set' => __('Set value')];
                if ($field['canClear']) {
                    $actions['clear'] = __('Clear value');
                }
                ?>
                <fieldset class="form-group" data-bulk-property="<?=_dh($propertyUri)?>" data-bulk-name="<?=_dh($name)?>">
                    <legend id="<?=$captionId?>"><?=_dh($control->getDescription())?></legend>
                    <?php if (isset($field['currentValue'])) : ?>
                        <p><?=_dh($field['currentValue'])?></p>
                    <?php endif; ?>
                    <div class="form_radlst bulk-metadata-operations">
                        <?php foreach ($actions as $action => $label) :
                            $actionId = _dh($name . '_operation_' . $action);
                            ?>
                            <span>
                                <input type="radio"
                                       id="<?=$actionId?>"
                                       data-bulk-operation
                                       name="<?=_dh($name . '_operation')?>"
                                       value="<?=_dh($action)?>"
                                       <?= $action === 'leave' ? 'checked' : '' ?>
                                       <?= $action === 'set' && !$canSet ? 'disabled' : '' ?>>
                                <label for="<?=$actionId?>"><?=_dh($label)?></label>
                            </span>
                        <?php endforeach; ?>
                    </div>
                    <?php if ($canSet) : ?>
                        <fieldset data-bulk-value hidden disabled>
                            <?php
                            $control->addAttribute('noLabel', 'noLabel');
                            $control->addAttribute('aria-labelledby', $captionId);
                            ?>
                            <?=$control->render()?>
                        </fieldset>
                    <?php endif; ?>
                    <p class="form-error" data-bulk-field-error role="status" hidden></p>
                </fieldset>
            <?php endforeach; ?>
            <p class="form-error" data-bulk-form-error role="status" hidden></p>
            <div class="form-toolbar">
                <button type="button" class="btn-success btn-secondary small" data-bulk-cancel>
                    <?=_dh(__('Cancel'))?>
                </button>
                <button type="submit" class="btn-success small" data-bulk-apply disabled>
                    <?=_dh(__('Apply changes'))?>
                </button>
            </div>
        </form>
    </div>
</div>
<script>
require(['taoItems/controller/items/bulkMetadataForm', 'uiForm'], function (initialize, uiForm) {
    const form = document.getElementById('bulk-metadata-form');
    if (form) {
        initialize(form, uiForm);
    }
});
</script>
