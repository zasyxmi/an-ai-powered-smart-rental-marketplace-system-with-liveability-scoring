import test from 'node:test';
import assert from 'node:assert/strict';
import { renderMarketplaceAnswer } from '../../public/js/ask-ai-format.js';

class Node {
    constructor(tag) { this.tag = tag; this.children = []; this.textContent = ''; }
    append(...nodes) { this.children.push(...nodes); }
}
const doc = { createElement: (tag) => new Node(tag) };
const flatten = (node) => [node, ...node.children.flatMap(flatten)];
const text = (node) => node.textContent + node.children.map(text).join('');

test('marketplace answers have paragraphs, readable bullet points and bold amounts', () => {
    const root = new Node('div');
    renderMarketplaceAnswer(root, '## Harga sewa\n\n- **Bulanan:** MYR 1,440.00\n- **Slot tersedia:** 4\n\nTempoh belum dinyatakan.', doc);
    assert.deepEqual(root.children.map(n => n.tag), ['h4', 'ul', 'p']);
    assert.equal(root.children[1].children.length, 2);
    assert.equal(flatten(root).filter(n => n.tag === 'strong').length, 2);
    assert.ok(text(root).includes('MYR 1,440.00'));
    assert.ok(text(root).includes('Tempoh belum dinyatakan.'));
});

test('inline list output is separated without changing money, units or negative values', () => {
    const root = new Node('div');
    renderMarketplaceAnswer(root, '**Harga** - **Kadar:** MYR 480.00 - **Jumlah:** MYR 1,440.00\nAdjustment: -20; distance 1-2 km.', doc);
    assert.equal(flatten(root).filter(n => n.tag === 'li').length, 2);
    assert.ok(text(root).includes('MYR 1,440.00'));
    assert.ok(text(root).includes('-20; distance 1-2 km.'));
    assert.ok(!text(root).includes('**'));
});

test('untrusted markup and links remain inert text rather than HTML or navigable URLs', () => {
    const root = new Node('div');
    const source = '<script>alert(1)</script> **<img src=x onerror=alert(1)>** [open](javascript:alert(1)) `rental_pricing`';
    renderMarketplaceAnswer(root, source, doc);
    assert.ok(text(root).includes('<script>alert(1)</script>'));
    assert.ok(text(root).includes('[open](javascript:alert(1))'));
    assert.ok(!flatten(root).some(n => ['script', 'img', 'a', 'iframe'].includes(n.tag)));
    assert.ok(text(root).includes('rental_pricing'));
});

test('multiline text, Unicode and missing input are handled without losing content', () => {
    const root = new Node('div');
    renderMarketplaceAnswer(root, 'Dua orang 😊\nMinimum 6 bulan.\n\nBelum disahkan.', doc);
    assert.equal(root.children.length, 2);
    assert.equal(flatten(root).filter(n => n.tag === 'br').length, 1);
    renderMarketplaceAnswer(root, null, doc);
    assert.ok(text(root).includes('Dua orang 😊'));
});
