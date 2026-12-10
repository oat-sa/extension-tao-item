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
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 31 Milk St # 960789 Boston, MA 02196 USA
 *
 * Copyright (c) 2014-2026 (original work) Open Assessment Technologies SA;
 *
 */
define([
    'lodash',
    'jquery',
    'i18n',
    'module',
    'layout/actions',
    'layout/actions/binder',
    'layout/section',
    'form/translation',
    'services/translation',
    'taoItems/previewer/factory',
    'core/logger',
    'core/request',
    'ui/feedback',
    'ui/taskQueue/taskQueue',
    'ui/dialog/confirm',
    'ui/dialog/alert',
    'ui/dialog/confirmDelete',
    'util/url',
    'uri',
    'util/wrapLongWords',
    'tpl!taoItems/controller/items/tpl/relatedTestsPopup',
    'tpl!taoItems/controller/items/tpl/relatedClassTestsPopup',
    'tpl!taoItems/controller/items/tpl/forbiddenClassAction',
    'css!taoItems/controller/items/css/relatedTestsPopup.css'
], function (
    _,
    $,
    __,
    module,
    actionManager,
    binder,
    section,
    translationFormFactory,
    translationService,
    previewerFactory,
    loggerFactory,
    request,
    feedback,
    taskQueue,
    confirmDialog,
    alertDialog,
    confirmDeleteDialog,
    urlUtil,
    uri,
    wrapLongWords,
    relatedTestsPopupTpl,
    relatedClassTestsPopupTpl,
    forbiddenClassActionTpl
) {
    'use strict';

    const logger = loggerFactory('taoItems/actions');

    binder.register('bulkDuplicate', function (actionContexts) {
        const tree = actionContexts && actionContexts.tree;
        const contexts = _.castArray(actionContexts || []);
        const ids = contexts.map(context => ({
            id: context.id,
            signature: context.signature,
            classUri: context.classUri ? uri.decode(context.classUri) : undefined
        }));

        if (!ids.length) {
            feedback().error(__('Select at least one item to duplicate.'));
            return Promise.reject(new Error(__('No items selected.')));
        }

        return new Promise((resolve, reject) => {
            confirmDialog(
                `<h2>${__('Duplicate selected resources?')}</h2><p>${__('Duplicates will appear alongside the originals, including related language versions.')}</p>`,
                () => {
                    const bulkSelection = tree && $(tree).data('jstreeBulkSelection');
                    if (bulkSelection) {
                        bulkSelection.clearSelection();
                    }
                    resolve();
                },
                () => reject(new Error(__('Duplication cancelled.'))),
                {
                    buttons: {
                        labels: {
                            ok: __('Duplicate'),
                            cancel: __('Cancel')
                        }
                    }
                }
            );
        }).then(() => request({
            url: this.url,
            method: 'POST',
            data: { ids },
            dataType: 'json'
        })).then(response => {
            if (!response.success) {
                throw new Error(response.errorMessage || __('Unable to queue item duplication.'));
            }
            const task = response.data && response.data.task;
            if (!task || !task.id) {
                throw new Error(__('Unable to queue item duplication.'));
            }
            const queuedTask = Object.assign({}, task, {
                status: task.status === 'Queued' ? 'created' : task.status,
                taskLabel: task.taskLabel || __('Duplicate %d items', ids.length)
            });
            const refreshTreeOnCompletion = completedTask => {
                if (completedTask.id === queuedTask.id && completedTask.status === 'completed') {
                    taskQueue.off('multitaskstatuschange', refreshTreeOnCompletion);
                    if (tree) {
                        $(tree).trigger('refresh.taotree');
                    }
                } else if (completedTask.id === queuedTask.id && completedTask.status === 'failed') {
                    taskQueue.off('multitaskstatuschange', refreshTreeOnCompletion);
                }
            };
            taskQueue.on('multitaskstatuschange', refreshTreeOnCompletion);
            const infoBox = feedback(null, {
                encodeHtml: false,
                timeout: { info: 8000 }
            }).info(__('Task %s has been moved to the background.', queuedTask.taskLabel));
            taskQueue.trigger('taskcreated', { task: queuedTask, sourceDom: infoBox.getElement() });
            return response;
        }).catch(error => {
            feedback().error(error.message || __('Unable to queue item duplication.'));
            throw error;
        });
    });

    binder.register('editBulkMetadata', function (actionContext) {
        const selection = $(actionContext.tree).data('jstreeBulkSelection');
        if (selection) {
            return selection.openMetadataEditor(data => request({
                url: this.url,
                method: 'POST',
                contentType: 'application/json',
                dataType: 'html',
                data: JSON.stringify(data)
            }));
        }
        alertDialog(__('No item selection is available.'));
    });

    binder.register('translateItem', function (actionContext) {
        section.current().updateContentBlock('<div class="main-container flex-container-full"></div>');
        const $container = $('.main-container', section.selected.panel);
        const { rootClassUri, id: resourceUri } = actionContext;
        translationFormFactory($container, { rootClassUri, resourceUri, allowDeletion: true })
            .on('edit', (id, language) => {
                return actionManager.exec('item-authoring', {
                    id,
                    language,
                    rootClassUri,
                    originResourceUri: resourceUri,
                    translation: true,
                    actionParams: ['originResourceUri', 'language', 'translation']
                });
            })
            .on('delete', function onDelete(id, language) {
                return translationService.deleteTranslation(resourceUri, language).then(() => {
                    feedback().success(__('Translation deleted'));
                    return this.refresh();
                });
            })
            .on('error', error => {
                logger.error(error);
                feedback().error(__('An error occurred while processing your request.'));
            });
    });

    binder.register('itemPreview', function itemPreview(actionContext) {
        const defaultConfig = {
            provider: 'qtiItem',
            state: {},
            uri: actionContext.id
        };
        const config = _.merge(defaultConfig, module.config());
        const previewerConfig = _.omit(
            {
                readOnly: false,
                fullPage: true,
                pluginsOptions: config.pluginsOptions
            },
            _.isUndefined
        );
        const getProvider = id => {
            if (!id || !config.providers) {
                return config.provider;
            }
            const previewerId = parseInt(`${id}`.split('-').pop(), 10) || 0;
            if (!config.providers[previewerId]) {
                return config.provider;
            }
            return config.providers[previewerId].id;
        };
        previewerFactory(getProvider(this.id) || 'qtiItem', config.uri, config.state, previewerConfig);
    });

    binder.register('deleteItem', function (actionContext) {
        return new Promise((resolve, reject) => {
            checkRelations({
                sourceId: actionContext.id,
                type: 'test' // Item relation is always a test
            }).then(responseRelated => {
                const relatedTests = responseRelated.data.relations;
                const name = prepareName($('a.clicked', actionContext.tree).text().trim());
                if (relatedTests.length === 0) {
                    confirmDialog(
                        __('Are you sure you want to delete the item %s?', `<b>${name}</b>`),
                        () => accept(actionContext, this.url, resolve, reject),
                        () => cancel(reject)
                    );
                } else {
                    alertDialog(
                        relatedTestsPopupTpl({
                            name,
                            number: relatedTests.length,
                            numberOther: relatedTests.length - 3 > 0 ? relatedTests.length - 3 : 0,
                            tests: relatedTests.length <= 3 ? relatedTests : relatedTests.slice(0, 3),
                            multiple: relatedTests.length > 1,
                            multipleOthers: relatedTests.length - 3 > 1
                        }),
                        () => cancel(reject)
                    );
                }
            });
        });
    });

    binder.register('deleteItemClass', function (actionContext) {
        return new Promise((resolve, reject) => {
            checkRelations({
                classId: actionContext.id,
                type: 'itemClass'
            })
                .then(responseRelated => {
                    const relatedTests = responseRelated.data.relations;
                    const name = prepareName($('a.clicked', actionContext.tree).text().trim());
                    if (relatedTests.length === 0) {
                        confirmDeleteDialog(
                            __('Are you sure you want to delete the class %s and all of its content?', `<b>${name}</b>`),
                            () => accept(actionContext, this.url, resolve, reject),
                            () => cancel(reject)
                        );
                    } else {
                        confirmDeleteDialog(
                            relatedClassTestsPopupTpl({
                                name,
                                number: relatedTests.length,
                                numberOther: relatedTests.length - 3 > 0 ? relatedTests.length - 3 : 0,
                                tests: relatedTests.length <= 3 ? relatedTests : relatedTests.slice(0, 3),
                                multiple: relatedTests.length > 1,
                                multipleOthers: relatedTests.length - 3 > 1
                            }),
                            () => accept(actionContext, this.url, resolve, reject),
                            () => cancel(reject)
                        );
                    }
                })
                .catch(errorObject => {
                    if (errorObject.response.code === 999) {
                        alertDialog(forbiddenClassActionTpl(), () => cancel(reject));
                    }
                });
        });
    });

    function checkRelations(data) {
        return request({
            url: urlUtil.route('index', 'ResourceRelations', 'tao'),
            data,
            method: 'GET',
            noToken: true
        });
    }

    function accept(actionContext, url, resolve, reject) {
        return request({
            url: url,
            method: 'POST',
            data: {
                uri: uri.decode(actionContext.uri),
                classUri: actionContext.classUri,
                id: actionContext.id,
                signature: actionContext.signature
            },
            dataType: 'json'
        }).then(function (response) {
            if (response.success && response.deleted) {
                feedback().success(response.message || __('Resource deleted'));

                if (actionContext.tree) {
                    $(actionContext.tree).trigger('removenode.taotree', [
                        {
                            id: actionContext.uri || actionContext.classUri
                        }
                    ]);
                }
                return resolve({
                    uri: actionContext.uri || actionContext.classUri
                });
            } else {
                if (response.success && !response.deleted) {
                    $(actionContext.tree).trigger('refresh.taotree');
                    reject(
                        response.msg ||
                            response.message ||
                            __('Unable to delete the selected resource because you do not have the required rights to delete part of its content.')
                    );
                }

                reject(response.msg || response.message || __('Unable to delete the selected resource'));
            }
        });
    }

    function cancel(reject) {
        reject({ cancel: true });
    }

    function prepareName(name) {
        if (name.length < 50) {
            return name;
        } else {
            return wrapLongWords(name, 50);
        }
    }
});
