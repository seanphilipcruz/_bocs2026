import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import assert from 'node:assert/strict';

// Characterization probes: success means the documented behavior was reproduced.
// Dependencies and network are mocked; original Vue source is read without editing it.
const root = process.argv[2] || '/Users/sean/Documents/Projects/BOCS_v2';
const read = relative => fs.readFileSync(path.join(root, relative), 'utf8');
const quietConsole = { debug() {}, error() {}, log() {} };
const stripImports = source => source.replace(/^import[\s\S]*?;\s*$/gm, '');
const results = [];

function moduleContext(file, typesFile, bindings) {
    const types = read(typesFile).replace(/export const /g, 'const ');
    const source = stripImports(read(file)).replace(/export default (\w+);?/, 'globalThis.subject = $1;');
    const context = vm.createContext({ console: quietConsole, ...bindings });
    vm.runInContext(types + '\n' + source, context, { filename: file });
    return context.subject;
}

function componentMethod(file, start, next, bindings) {
    const source = read(file);
    const begin = source.indexOf(start);
    const end = source.indexOf(next, begin);
    assert.ok(begin >= 0 && end > begin, 'Method boundaries must exist');
    return vm.runInNewContext('({' + source.slice(begin, end) + '})', {
        console: quietConsole,
        ...bindings,
    });
}

const axios = {
    defaults: { headers: { common: {} } },
    interceptors: { response: { use() {} } },
};
const apiSource = stripImports(read('src/services/api.js'))
    .replace('export const normalizeApiError', 'const normalizeApiError')
    .replace('export default ApiService;', 'globalThis.normalize = normalizeApiError;');
const apiContext = vm.createContext({ axios, process: { env: { NODE_ENV: 'test' } } });
vm.runInContext(apiSource, apiContext, { filename: 'src/services/api.js' });

const serverFailure = apiContext.normalize({
    message: 'Request failed with status code 500',
    response: {
        status: 500,
        data: {
            code: 'server_error',
            message: 'Please try again later.',
            error: { request_id: 'audit-fixture-request-id', category: 'application_error' },
        },
    },
});
assert.equal(serverFailure.response.data.error, undefined);
results.push({ probe: 'Normalization loses server error metadata', observed: 'Body request_id and category are discarded' });

const timeout = apiContext.normalize({ code: 'ECONNABORTED', message: 'timeout exceeded' });
assert.equal(timeout.response.data.code, 'network_error');
assert.equal(timeout.response.status, undefined);
results.push({ probe: 'Timeout normalization', observed: 'Body code becomes network_error and a response object is synthesized; transport code remains ECONNABORTED' });

const validation = apiContext.normalize({
    code: 'ERR_BAD_REQUEST',
    message: 'Request failed with status code 422',
    response: { status: 422, data: { code: 'validation_error', errors: { product: ['Product is required.'] } } },
});
assert.equal(validation.response.data.message, 'Product is required.');
assert.equal(validation.response.data.errors.product[0], 'Product is required.');
results.push({ probe: 'Validation normalization baseline', observed: 'First field message and errors map are preserved' });

const contracts = moduleContext('src/store/modules/contract.js', 'src/store/types/contract.js', {
    ContractService: { async store() { throw validation; } },
});
const dispatched = await contracts.actions['store/contract']({ commit() {} }, {});
assert.equal(dispatched.status, 422);
results.push({ probe: 'Vuex contract write failure', observed: 'Rejected 422 service call becomes a fulfilled Vuex action' });

const contractMethods = componentMethod(
    'src/components/forms/Contract.vue',
    'async store_contract() {',
    'async update_contract() {',
    { STORE_CONTRACT: 'store/contract' },
);
let navigated = false;
const contractNotices = [];
await contractMethods.store_contract.call({
    form: {},
    $store: { dispatch: () => contracts.actions['store/contract']({ commit() {} }, {}) },
    $router: { async push() { navigated = true; } },
    async respondWithSnackbar(message, kind) { contractNotices.push({ message, kind }); },
});
assert.equal(navigated, true);
assert.equal(contractNotices[0].kind, undefined);
results.push({ probe: 'Contract form after rejected save', observed: 'Navigates to contracts and displays validation message through success snackbar path' });

const rateLimited = apiContext.normalize({
    code: 'ERR_BAD_REQUEST',
    message: 'Request failed with status code 429',
    response: { status: 429, headers: { 'retry-after': '60' }, data: { code: 'too_many_requests', message: 'Too many attempts.' } },
});
const auth = moduleContext('src/store/modules/auth.js', 'src/store/types/auth.js', {
    AuthenticationService: { async login() { throw rateLimited; } },
    AuthStorageService: { load() { return null; } },
    ApiService: {},
});
const loginMethods = componentMethod('src/pages/Login.vue', 'async submit() {', 'disableLogin(time) {', { LOGIN: 'auth/login' });
const loginNotices = [];
const loginState = {
    form: {},
    attempts: 0,
    $store: { dispatch: () => auth.actions['auth/login']({ commit() {} }, {}) },
    $router: { async push() { throw new Error('Unexpected navigation'); } },
    async respondWithSnackbar(message) { loginNotices.push(message); },
};
await loginMethods.submit.call(loginState);
assert.match(loginNotices[0], /email or password.*incorrect/i);
assert.equal(loginState.attempts, 0);
results.push({ probe: 'Login after HTTP 429', observed: 'Shows incorrect-credentials message, ignores Retry-After, leaves attempt counter at zero' });

process.stdout.write(JSON.stringify({
    scope: 'Source-executed characterization with mocked transport and UI; no browser or live API requests',
    sourceRoot: root,
    probes: results,
}, null, 2) + '\n');
