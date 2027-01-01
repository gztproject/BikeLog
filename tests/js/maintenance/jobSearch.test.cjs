const test = require('node:test');
const assert = require('node:assert/strict');

const { findTasks, taskCalled } = require('../../../assets/js/maintenance/jobSearch');

const tasks = ['Menjava zračnega filtra', 'Menjava oljnega filtra', 'Čiščenje uplinjača', 'Mazanje verige'].map((name, id) => ({ id: String(id), name }));
const found = (text) => findTasks(tasks, text).map(({ name }) => name);

test('a task is found by any of its words, in any order', () => {
    assert.deepEqual(found('filtra'), ['Menjava zračnega filtra', 'Menjava oljnega filtra']);
    assert.deepEqual(found('filtra olj'), ['Menjava oljnega filtra']);
    assert.deepEqual(found('varjenje izpuha'), []);
});

test('capitals and the marks on letters do not matter', () => {
    assert.deepEqual(found('CISCENJE'), ['Čiščenje uplinjača']);
    assert.deepEqual(found('zrač'), ['Menjava zračnega filtra']);
});

test('with nothing typed in, every task is on offer', () => {
    assert.equal(found('').length, 4);
    assert.equal(found('   ').length, 4);
});

test('what is called exactly like a task is that task, and a part of its name is not', () => {
    assert.equal(taskCalled(tasks, ' mazanje  VERIGE ').id, '3');
    assert.equal(taskCalled(tasks, 'mazanje'), null);
    assert.equal(taskCalled(tasks, ''), null);
});
