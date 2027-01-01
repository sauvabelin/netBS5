// Run with: node --test tests/assets/*.test.mjs
import assert from 'node:assert/strict';
import test from 'node:test';
import { renderFamilyList } from '../../assets/lib/family_renderer.js';

// Parents type most of these themselves, and the SG sees them on "Ajouter un membre".
const attack = '"><img src=x onerror=alert(1)>';

test('nothing typed by a famille becomes HTML', () => {
    const html = renderFamilyList([{
        id: attack,
        nom: attack,
        geniteurs: [{ prenom: attack, visualNom: attack }],
        membres: [{ fullName: attack, activeAttribution: { representation: attack } }],
        sendingAdresse: { rue: attack, npa: attack, localite: attack },
    }]);

    assert.ok(!html.includes('<img'));
    assert.ok(!html.includes('"">'));
    assert.equal(html.split('&quot;&gt;&lt;img src=x onerror=alert(1)&gt;').length - 1, 10);
});

test('an ordinary famille is shown as typed', () => {
    const html = renderFamilyList([{
        id: 12,
        nom: "D'Été",
        geniteurs: [{ prenom: 'Zoé', visualNom: "D'Été" }],
        membres: [{ fullName: "Léa D'Été", activeAttribution: null }],
        sendingAdresse: { rue: 'Rue du Lac 1', npa: 1000, localite: null },
    }], '12');

    assert.ok(html.includes('data-family-id="12"'));
    assert.ok(html.includes('list-group-item active'));
    assert.ok(html.includes("Famille D'Été"));
    assert.ok(html.includes("<div>Zoé D'Été</div>"));
    assert.ok(html.includes('Rue du Lac 1<br/>1000 - </address>'));
    assert.ok(!html.includes('null'));
});
