'use strict';

// Run: node --test tests/client-side/dropzone-extensions.test.js (ClientSideTest.phpt runs it when Node.js is available)
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const RESPONSE_ERROR = 'File {{fileName}} failed to upload ({{statusCode}}).';

/**
 * Loads the extensions with stubbed dependencies and returns the messages passed to toastr by the `toastr_error` extension.
 */
function triggerError(fileName, payload, xhr) {
	const extensions = {};
	const messages = [];
	const handlers = {};
	const modules = {
		'./dropzone-factory': { registerExtension: (name, callback) => { extensions[name] = callback; } },
		'toastr': { error: (message) => messages.push(message) },
	};

	vm.runInNewContext(
		fs.readFileSync(path.join(__dirname, '../../src/client-side/dropzone-extensions.js'), 'utf8'),
		{ module: {}, require: (name) => modules[name] }
	);

	extensions.toastr_error({
		dropzone: {
			options: { dictResponseError: RESPONSE_ERROR },
			on: (event, handler) => { handlers[event] = handler; },
		},
	});
	handlers.error({ name: fileName }, payload, xhr);

	return messages;
}

test('The file name is shown as text', () => {
	assert.deepStrictEqual(
		triggerError('<b>bold</b>.png', 'File {{fileName}} failed to upload.'),
		['File <strong>&lt;b&gt;bold&lt;/b&gt;.png</strong> failed to upload.']
	);
	assert.deepStrictEqual(triggerError('"\'&.png', '{{fileName}}'), ['<strong>&quot;&#39;&amp;.png</strong>']);
});

test('Replacement patterns in the file name are not interpreted', () => {
	assert.deepStrictEqual(triggerError("$&$'$`.png", 'File {{fileName}} x'), ["File <strong>$&amp;$&#39;$`.png</strong> x"]);
});

test('The message is shown as text', () => {
	// e.g. a custom translation of a dict_* message
	assert.deepStrictEqual(triggerError('a.png', '<i>{{fileName}}</i> failed'), ['&lt;i&gt;<strong>a.png</strong>&lt;/i&gt; failed']);
	assert.deepStrictEqual(triggerError('a.png', '{{fileName}} & {{fileName}}'), ['<strong>a.png</strong> &amp; <strong>a.png</strong>']);
	// a short text of the server
	assert.deepStrictEqual(triggerError('a.png', 'Upload failed & retry.', { status: 500 }), ['Upload failed &amp; retry.']);
});

test('An HTML page or a long text of the server is replaced by the generic message', () => {
	const generic = ['File <strong>a.png</strong> failed to upload (502).'];

	assert.deepStrictEqual(triggerError('a.png', '<html><body><h1>502 Bad Gateway</h1></body></html>', { status: 502 }), generic);
	assert.deepStrictEqual(triggerError('a.png', '<!DOCTYPE html>', { status: 502 }), generic);
	assert.deepStrictEqual(triggerError('a.png', 'x'.repeat(301), { status: 502 }), generic);
	assert.deepStrictEqual(triggerError('a.png', 'x'.repeat(300), { status: 502 }), ['x'.repeat(300)]);
	// messages of Dropzone itself (no response) are kept
	assert.deepStrictEqual(triggerError('a.png', 'x'.repeat(301)), ['x'.repeat(301)]);
});

test('Non-string payloads are ignored', () => {
	assert.deepStrictEqual(triggerError('a.png', { snippets: {} }, { status: 406 }), []);
});
