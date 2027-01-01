import assert from 'node:assert/strict';
import { test } from 'node:test';
import { packForm } from '../../assets/lib/pack_form.js';

// Read back by LargePost::unpack(), see LargePostTest.
test('a form of any size becomes one field, in order, repeated names included', () => {
    const form = new FormData();
    for (let i = 0; i < 1500; i++) form.append(`form[items][${i}][nom]`, `é ${i}`);
    form.append('form[tags][]', 'x');
    form.append('form[tags][]', 'y');

    packForm(form);

    assert.deepEqual([...form.keys()], ['_packed']);
    const fields = JSON.parse(form.get('_packed'));
    assert.equal(fields.length, 1502);
    assert.deepEqual(fields[1499], ['form[items][1499][nom]', 'é 1499']);
    assert.deepEqual(fields.slice(-2), [['form[tags][]', 'x'], ['form[tags][]', 'y']]);
});
