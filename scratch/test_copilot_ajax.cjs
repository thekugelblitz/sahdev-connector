const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const path = require('node:path');
const run = mode => JSON.parse(execFileSync(process.env.SAHDEV_PHP || 'php', [path.join(__dirname, 'run_copilot_ajax_fixture.php'), mode], { encoding: 'utf8' }));
const message = run('message');
assert.equal(message.success, true, message.message || message.error);
assert.equal(message.reply, 'Copilot works without Ticket AI');
assert.ok(message.session_uuid.startsWith('copilot_'));
for (const mode of ['missing_token', 'invalid_token']) {
    const result = run(mode);
    assert.equal(result.status, 'error');
    assert.match(result.message, /Invalid CSRF token/);
}
assert.match(run('forbidden').message, /Access Denied/);
assert.match(run('stream_get').message, /POST required/, 'copilot_stream refuses GET');
assert.match(run('stream_no_token').message, /Invalid CSRF token/, 'copilot_stream needs the CSRF token');
assert.match(run('empty_message').message, /Message cannot be empty/);
assert.equal(run('execute').success, true, 'Confirmed operation dispatches without Ticket AI');
assert.equal(run('rollback').success, true, 'Rollback dispatches without Ticket AI');
// The client memory has no ticket: 6.10.16 answered "Missing Ticket ID." here. Client 0 gives ClientMemoryPage's own answer.
assert.match(run('client_memory').message, /This client no longer exists/, 'client_memory reaches its page without a ticket');
assert.match(run('client_memory_forbidden').message, /Access Denied.*client_memory/, 'client_memory needs its permission');
console.log('PASS: 11 production AJAX scenarios (client memory, messages, missing/invalid CSRF, streaming by GET or without CSRF, permissions, empty input, execution, rollback).');
