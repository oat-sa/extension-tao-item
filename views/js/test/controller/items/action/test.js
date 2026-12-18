define([
    'jquery',
    'taoItems/controller/items/action',
    'taoItems/test/controller/items/action/binderMock'
], function($) {
    'use strict';

    const state = window.bulkDuplicateActionMocks;

    function runBulkDuplicate(responsePromise) {
        state.reset();
        state.requestPromise = responsePromise;

        const tree = document.createElement('div');
        let clearCount = 0;
        $(tree).data('jstreeBulkSelection', {
            clearSelection: function() {
                clearCount += 1;
            }
        });

        const promise = state.handlers.bulkDuplicate.call({ url: '/items/bulkDuplicate' }, {
            tree: tree,
            id: 'http://example.com/items#item',
            signature: 'signature'
        });
        state.confirmAccept();

        return {
            promise: promise,
            clearCount: function() { return clearCount; }
        };
    }

    QUnit.module('bulk duplicate action');

    QUnit.test('keeps selection when the POST fails', function(assert) {
        const done = assert.async();
        const action = runBulkDuplicate(Promise.reject(new Error('Request failed')));

        assert.strictEqual(action.clearCount(), 0, 'selection remains while the request is pending');
        action.promise.then(function() {
            assert.ok(false, 'the request should fail');
            done();
        }, function() {
            assert.strictEqual(action.clearCount(), 0, 'selection remains after the failed request');
            done();
        });
    });

    QUnit.test('clears selection after the task is accepted', function(assert) {
        const done = assert.async();
        const action = runBulkDuplicate(Promise.resolve({
            success: true,
            data: { task: { id: 'task-1', status: 'Queued' } }
        }));

        assert.strictEqual(action.clearCount(), 0, 'selection remains until the response is received');
        action.promise.then(function() {
            assert.strictEqual(action.clearCount(), 1, 'selection clears after a valid queued task is returned');
            done();
        }, function(error) {
            assert.ok(false, error.message);
            done();
        });
    });
});
