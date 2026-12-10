define(['jquery'], function ($) {
    'use strict';

    const moduleId = 'taoItems/controller/items/bulkMetadataForm';
    const requestModuleId = 'core/request';
    const urlModuleId = 'util/url';

    function setupForm() {
        $('#qunit-fixture').html(`
            <form data-validate-url="/validate" data-apply-url="/apply" data-selection='["item://1"]'>
                <fieldset data-bulk-property="property://name" data-bulk-name="name">
                    <input type="radio" data-bulk-operation name="name-operation" value="leave" checked>
                    <input type="radio" data-bulk-operation name="name-operation" value="set">
                    <fieldset data-bulk-value hidden disabled><input name="name" value=""></fieldset>
                    <p data-bulk-field-error hidden></p>
                </fieldset>
                <fieldset data-bulk-property="property://parent" data-bulk-name="parent">
                    <input type="radio" data-bulk-operation name="parent-operation" value="leave" checked>
                    <input type="radio" data-bulk-operation name="parent-operation" value="set">
                    <fieldset data-bulk-value hidden disabled><input name="parent" value=""></fieldset>
                    <p data-bulk-field-error hidden></p>
                </fieldset>
                <fieldset data-bulk-property="property://child" data-bulk-name="child">
                    <input type="radio" data-bulk-operation name="child-operation" value="leave" checked>
                    <input type="radio" data-bulk-operation name="child-operation" value="set">
                    <fieldset data-bulk-value hidden disabled>
                        <select name="child" data-depends-on-property="parent"><option value="">Choose</option></select>
                    </fieldset>
                    <p data-bulk-field-error hidden></p>
                </fieldset>
                <p data-bulk-form-error hidden></p>
                <button type="button" data-bulk-cancel></button>
                <button type="submit" data-bulk-apply disabled></button>
            </form>
        `);
        return document.querySelector('#qunit-fixture form');
    }

    function loadController(requestStub) {
        define(requestModuleId, [], function () { return requestStub; });
        define(urlModuleId, [], function () {
            return { route: function () { return '/choices'; } };
        });
        return new Promise(function (resolve, reject) {
            requirejs.undef(moduleId);
            require([moduleId], resolve, reject);
        });
    }

    function initialize(form, initializeController) {
            form.id = 'bulk-metadata-form';
            initializeController(form, {
            htmlEditors: {},
            initPropertyWidgets: function () {}
        });
        const field = form.querySelector('[data-bulk-property="property://name"]');
        field.querySelector('[value="set"]').checked = true;
        field.querySelector('[data-bulk-value]').hidden = false;
        field.querySelector('[data-bulk-value]').disabled = false;
        field.querySelector('input[name="name"]').value = 'value';
        return field;
    }

    function flush(delay) {
        return new Promise(resolve => setTimeout(resolve, delay || 10));
    }

    QUnit.module('bulkMetadataForm', {
        afterEach: function () {
            [moduleId, requestModuleId, urlModuleId].forEach(id => requirejs.undef(id));
        }
    });

    QUnit.test('enables Apply after successful validation and keeps it disabled on failure', function (assert) {
        const ready = assert.async();
        const replies = [
            Promise.resolve({ success: true }),
            Promise.resolve({ success: false, errors: { 'property://name': 'Invalid value.' } })
        ];
        loadController(() => replies.shift()).then(controller => {
            const form = setupForm();
            const field = initialize(form, controller);
            const apply = form.querySelector('[data-bulk-apply]');
            field.querySelector('input[name="name"]').dispatchEvent(new Event('input', { bubbles: true }));
            return flush(280).then(() => {
                assert.notOk(apply.disabled, 'validated draft enables Apply');
                field.querySelector('input[name="name"]').value = 'invalid';
                field.querySelector('input[name="name"]').dispatchEvent(new Event('input', { bubbles: true }));
                return flush(280).then(() => {
                    assert.ok(apply.disabled, 'validation failure keeps Apply disabled');
                    assert.strictEqual(field.querySelector('[data-bulk-field-error]').textContent, 'Invalid value.');
                    ready();
                });
            });
        }).catch(error => { assert.ok(false, error.message); ready(); });
    });

    QUnit.test('late validation cannot enable Apply for a newer draft', function (assert) {
        const ready = assert.async();
        const pending = [];
        loadController(() => new Promise(resolve => pending.push(resolve))).then(controller => {
            const form = setupForm();
            const field = initialize(form, controller);
            const input = field.querySelector('input[name="name"]');
            const apply = form.querySelector('[data-bulk-apply]');
            input.dispatchEvent(new Event('input', { bubbles: true }));
            return flush(280).then(() => {
                input.value = 'new draft';
                input.dispatchEvent(new Event('input', { bubbles: true }));
                return flush(280).then(() => {
                    pending[0]({ success: true });
                    return flush().then(() => {
                        assert.ok(apply.disabled, 'old response does not enable Apply');
                        pending[1]({ success: true });
                        return flush().then(() => {
                            assert.notOk(apply.disabled, 'new response enables Apply');
                            ready();
                        });
                    });
                });
            });
        }).catch(error => { assert.ok(false, error.message); ready(); });
    });

    QUnit.test('failed dependent choice request can be retried successfully', function (assert) {
        const ready = assert.async();
        let choiceCalls = 0;
        loadController(payload => {
            if (payload.url === '/choices') {
                choiceCalls++;
                return choiceCalls === 1
                    ? Promise.reject(new Error('network error'))
                    : Promise.resolve({ data: [{ label: 'Child', uri: 'child://1' }] });
            }
            return Promise.resolve({ success: true });
        }).then(controller => {
            const form = setupForm();
            const parent = form.querySelector('[data-bulk-property="property://parent"]');
            const parentInput = parent.querySelector('input[name="parent"]');
            const child = form.querySelector('select[name="child"]');
            initialize(form, controller);
            parent.querySelector('[value="set"]').checked = true;
            parent.querySelector('[data-bulk-value]').hidden = false;
            parent.querySelector('[data-bulk-value]').disabled = false;
            parentInput.value = 'parent://1';
            parentInput.dispatchEvent(new Event('input', { bubbles: true }));
            return flush().then(() => {
                assert.strictEqual(choiceCalls, 1, 'initial choice request failed');
                assert.strictEqual(form.querySelector('[data-bulk-field-error]').textContent, '', 'the failed choice request leaves no invalid choice selected');
                parentInput.value = 'parent://2';
                parentInput.dispatchEvent(new Event('input', { bubbles: true }));
                return flush(280).then(() => {
                    assert.strictEqual(choiceCalls, 2, 'retry issues a new choice request');
                    assert.strictEqual(child.querySelector('option[value="child://1"]').textContent, 'Child', 'retry populates choices');
                    ready();
                });
            });
        }).catch(error => { assert.ok(false, error.message); ready(); });
    });
});
