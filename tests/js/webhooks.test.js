'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const {canRetry, endpointChanges} = require('../../js/app.js');

const endpoint = {id: 'endpoint', name: null, url: 'https://hooks.example.invalid/a', events: ['b', 'a'], signing_enabled: false, is_active: true};

test('a webhook edit sends only the fields the editor changed', () => {
	const form = {name: '', url: endpoint.url, events: ['a', 'b'], signing_enabled: false};
	assert.deepEqual(endpointChanges(endpoint, form), {});
	assert.deepEqual(endpointChanges(endpoint, {...form, name: 'New'}), {name: 'New'});
	assert.deepEqual(endpointChanges(endpoint, {...form, events: ['a'], signing_enabled: true}), {events: ['a'], signing_enabled: true});
});

test('retry is offered only when Assinafy would accept it', () => {
	const failed = {id: 'delivery', endpoint_id: 'endpoint', event: 'a', delivered: false};
	assert.equal(canRetry(failed, [{...endpoint, is_held: true}]), true);
	assert.equal(canRetry({...failed, delivered: true}, [endpoint]), false);
	assert.equal(canRetry({...failed, event: 'webhook_test'}, [endpoint]), false);
	assert.equal(canRetry({...failed, event: 'c'}, [endpoint]), false);
	assert.equal(canRetry(failed, [{...endpoint, is_active: false}]), false);
	assert.equal(canRetry(failed, []), false);
});
