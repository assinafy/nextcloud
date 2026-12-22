'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const {waitingForSigner} = require('../../js/app.js');

test('embedded signing uses the first pending document still waiting for that recipient', () => {
	const signer = {id: 'recipient', completed: false};
	const pending = {status: 'pending_signature', signers: [signer]};
	const documents = [
		{...pending, status: 'rejected_by_user'},
		{...pending, is_closed: true},
		{...pending, signers: [{...signer, completed: true}]},
		{...pending, signers: [{id: signer.id}]},
		{...pending, signers: []},
		pending,
	];
	assert.equal(documents.find((doc) => waitingForSigner(doc, signer.id)), pending);
	assert.equal(waitingForSigner({status: pending.status, assignment: {signers: [signer]}}, signer.id), signer);
});
