'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const {tabIndexForKey} = require('../../js/app.js');

test('work-area tabs wrap and support Home and End', () => {
	assert.equal(tabIndexForKey(4, 5, 'ArrowRight'), 0);
	assert.equal(tabIndexForKey(0, 5, 'ArrowLeft'), 4);
	assert.equal(tabIndexForKey(3, 5, 'Home'), 0);
	assert.equal(tabIndexForKey(1, 5, 'End'), 4);
	assert.equal(tabIndexForKey(2, 5, 'Enter'), null);
});
