/* eslint-disable no-undef */
(function() {
    'use strict';

    const state = window.bulkDuplicateActionMocks = {
        handlers: {},
        confirmAccept: null,
        requestPromise: null,
        errors: [],
        taskEvents: [],
        reset: function() {
            this.confirmAccept = null;
            this.requestPromise = null;
            this.errors = [];
            this.taskEvents = [];
        }
    };

    define('taoItems/test/controller/items/action/binderMock', [], function() {
        return {
            register: function(name, handler) {
                state.handlers[name] = handler;
            }
        };
    });

    define('taoItems/test/controller/items/action/requestMock', [], function() {
        return function() {
            return state.requestPromise;
        };
    });

    define('taoItems/test/controller/items/action/confirmMock', [], function() {
        return function(message, accept) {
            state.confirmAccept = accept;
        };
    });

    define('taoItems/test/controller/items/action/feedbackMock', [], function() {
        const api = {
            error: function(message) {
                state.errors.push(message);
            },
            info: function() {
                return { getElement: function() { return document.createElement('div'); } };
            }
        };

        return function() {
            return api;
        };
    });

    define('taoItems/test/controller/items/action/taskQueueMock', [], function() {
        return {
            on: function() {},
            off: function() {},
            trigger: function(name, data) {
                state.taskEvents.push({ name: name, data: data });
            }
        };
    });
})();
