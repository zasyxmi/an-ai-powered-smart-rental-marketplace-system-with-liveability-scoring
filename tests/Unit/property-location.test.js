import test from 'node:test';
import assert from 'node:assert/strict';
import { coordinates, structuredAddress, initLocation, loadGoogleMaps } from '../../public/js/property-location.js';

class Element {
    value = '';
    textContent = '';
    disabled = true;
    hidden = true;
    children = [];
    listeners = {};
    addEventListener(name, handler) { (this.listeners[name] ??= []).push(handler); }
    emit(name, event = {}) { for (const handler of this.listeners[name] ?? []) handler(event); }
    replaceChildren() { this.children = []; }
    append(element) { this.children.push(element); }
}

function fixture({ editable = true, key = true, lat = '3.0724000', lng = '101.4884000' } = {}) {
    globalThis.window = new EventTarget();
    globalThis.document = { createElement: () => new Element() };
    const fields = Object.fromEntries(['address', 'city', 'state', 'postcode', 'latitude', 'longitude'].map(name => [name, new Element()]));
    Object.assign(fields.latitude, { value: lat });
    Object.assign(fields.longitude, { value: lng });
    fields.address.value = 'Manually corrected unit address';
    fields.city.value = 'Original city';
    const elements = Object.fromEntries(['canvas', 'status', 'search', 'search-button', 'results'].map(name => [`[data-location-${name}]`, new Element()]));
    const root = {
        dataset: { editable: String(editable), browserKey: key ? 'synthetic-test-configuration' : '', mapId: 'DEMO_MAP_ID', latitude: lat, longitude: lng },
        closest: () => ({ elements: { namedItem: name => fields[name] } }),
        querySelector: selector => elements[selector],
    };
    const maps = [], markers = [], requests = [], libraries = [];
    class Map extends Element {
        constructor(canvas, options) { super(); this.options = options; maps.push(this); }
        addListener(name, callback) { this.addEventListener(name, callback); }
        panTo(point) { this.center = point; }
        setZoom(zoom) { this.zoom = zoom; }
    }
    class Marker extends Element {
        constructor(options) { super(); Object.assign(this, options); markers.push(this); }
    }
    class Geocoder {
        geocode(request, callback) { requests.push({ request, callback }); }
    }
    const load = async () => ({ importLibrary: async name => {
        libraries.push(name);
        return name === 'maps' ? { Map } : name === 'marker' ? { AdvancedMarkerElement: Marker } : { Geocoder };
    } });
    return { root, load, fields, maps, markers, requests, libraries,
        status: elements['[data-location-status]'], canvas: elements['[data-location-canvas]'],
        search: elements['[data-location-search]'], button: elements['[data-location-search-button]'], results: elements['[data-location-results]'] };
}

const tick = () => new Promise(resolve => setImmediate(resolve));
const component = (type, name) => ({ types: [type], long_name: name });
const result = (lat = 3.1, lng = 101.6) => ({ formatted_address: '12 Jalan Example, Shah Alam',
    geometry: { location: { lat: () => lat, lng: () => lng } },
    address_components: [component('route', 'Jalan Example'), component('street_number', '12'), component('locality', 'Shah Alam'),
        component('administrative_area_level_1', 'Selangor'), component('postal_code', '40000')] });

test('coordinates accept world boundaries and zero while rejecting missing, invalid and out-of-range values', () => {
    assert.deepEqual(coordinates('0', '0'), { lat: 0, lng: 0 });
    assert.deepEqual(coordinates('-90', '180'), { lat: -90, lng: 180 });
    for (const pair of [['', '101'], ['3', ''], [null, null], ['NaN', '101'], ['91', '0'], ['0', '-181']]) assert.equal(coordinates(...pair), null);
});

test('structured components are type-based and missing data is blank, including non-Malaysian postcodes', () => {
    assert.deepEqual(structuredAddress(result()), { address: '12 Jalan Example', city: 'Shah Alam', state: 'Selangor', postcode: '40000' });
    assert.deepEqual(structuredAddress({ formatted_address: 'Unstructured location' }), { address: 'Unstructured location', city: '', state: '', postcode: '' });
    assert.equal(structuredAddress({ address_components: [component('postal_code', 'AB123')] }).postcode, '');
    assert.equal(structuredAddress({ address_components: [component('administrative_area_level_2', 'Petaling')] }).city, 'Petaling');
});

test('missing key never loads Google and preserves manual fields', async () => {
    const f = fixture({ key: false });
    await initLocation(f.root, () => assert.fail('Google must not be loaded'));
    assert.match(f.status.textContent, /not configured/);
    assert.equal(f.fields.address.value, 'Manually corrected unit address');
    assert.equal(f.canvas.hidden, true);
});

test('existing marker loads without geocoding or overwriting saved address', async () => {
    const f = fixture();
    await initLocation(f.root, f.load);
    assert.deepEqual(f.markers[0].position, { lat: 3.0724, lng: 101.4884 });
    assert.equal(f.markers[0].gmpDraggable, true);
    assert.equal(f.requests.length, 0);
    assert.equal(f.fields.address.value, 'Manually corrected unit address');
});

test('empty new property uses Malaysia center with no fabricated marker or saved coordinates', async () => {
    const f = fixture({ lat: '', lng: '' });
    await initLocation(f.root, f.load);
    assert.deepEqual(f.maps[0].options.center, { lat: 4.2105, lng: 101.9758 });
    assert.equal(f.markers[0].position, undefined);
    assert.equal(f.fields.latitude.value, '');
});

test('public marker cannot drag and registers no editing or geocoding handlers', async () => {
    const f = fixture({ editable: false });
    await initLocation(f.root, f.load);
    assert.equal(f.markers[0].gmpDraggable, false);
    assert.deepEqual(f.markers[0].listeners, {});
    assert.deepEqual(f.maps[0].listeners, {});
    assert.deepEqual(f.libraries, ['maps', 'marker']);
});

test('public property without valid coordinates does not load Google', async () => {
    const f = fixture({ editable: false, lat: '' });
    await initLocation(f.root, () => assert.fail('No coordinates'));
    assert.match(f.status.textContent, /No valid location/);
});

test('map click reverse geocodes and synchronizes coordinate precision and structured fields', async () => {
    const f = fixture();
    await initLocation(f.root, f.load);
    f.maps[0].emit('click', { latLng: { lat: () => 3.1, lng: () => 101.6 } });
    assert.equal(f.fields.latitude.value, '3.1000000');
    assert.equal(f.fields.address.value, '');
    assert.deepEqual(f.requests[0].request, { location: { lat: 3.1, lng: 101.6 } });
    f.requests[0].callback([result()], 'OK');
    await tick();
    assert.equal(f.fields.city.value, 'Shah Alam');
    assert.equal(f.fields.postcode.value, '40000');
});

test('dragging advanced marker performs reverse lookup', async () => {
    const f = fixture();
    await initLocation(f.root, f.load);
    f.markers[0].position = { lat: 3.2, lng: 101.7 };
    f.markers[0].emit('gmp-dragend');
    f.requests[0].callback([result(3.2, 101.7)], 'OK');
    await tick();
    assert.equal(f.fields.longitude.value, '101.7000000');
});

test('manual edits made during reverse lookup survive its late response', async () => {
    const f = fixture();
    await initLocation(f.root, f.load);
    f.maps[0].emit('click', { latLng: { lat: 3.1, lng: 101.6 } });
    f.fields.address.value = 'My corrected apartment number';
    f.fields.address.emit('input');
    f.requests[0].callback([result()], 'OK');
    await tick();
    assert.equal(f.fields.address.value, 'My corrected apartment number');
    assert.match(f.status.textContent, /manual edits were kept/);
});

test('out-of-order reverse lookups cannot restore an older selection', async () => {
    const f = fixture();
    await initLocation(f.root, f.load);
    f.maps[0].emit('click', { latLng: { lat: 3.1, lng: 101.6 } });
    f.maps[0].emit('click', { latLng: { lat: 3.2, lng: 101.7 } });
    const newer = result(3.2, 101.7);
    newer.address_components = [];
    newer.formatted_address = 'New selection';
    f.requests[1].callback([newer], 'OK');
    f.requests[0].callback([result()], 'OK');
    await tick();
    assert.equal(f.fields.address.value, 'New selection');
    assert.equal(f.fields.latitude.value, '3.2000000');
    assert.equal(f.fields.city.value, '');
});

test('ambiguous forward search waits for explicit choice and renders labels as text', async () => {
    const f = fixture();
    await initLocation(f.root, f.load);
    f.search.value = 'Shah Alam';
    f.button.emit('click');
    const second = result(3.3, 101.8);
    second.formatted_address = '<img onerror=alert(1)> Approximate address';
    second.partial_match = true;
    f.requests[0].callback([result(), second], 'OK');
    await tick();
    assert.equal(f.results.children.length, 2);
    assert.equal(f.fields.address.value, 'Manually corrected unit address');
    assert.deepEqual(f.requests[0].request.componentRestrictions, { country: 'MY' });
    assert.match(f.results.children[1].textContent, /approximate/);
    f.results.children[1].emit('click');
    assert.equal(f.fields.latitude.value, '3.3000000');
    assert.equal(f.results.children.length, 0);
    assert.equal(f.maps[0].zoom, 16);
});

test('manual coordinate change moves marker without overwriting the address', async () => {
    const f = fixture();
    await initLocation(f.root, f.load);
    f.fields.latitude.value = '3.4';
    f.fields.latitude.emit('input');
    f.fields.latitude.emit('change');
    assert.equal(f.markers[0].position.lat, 3.4);
    assert.equal(f.fields.address.value, 'Manually corrected unit address');
    assert.equal(f.requests.length, 0);
});

for (const status of ['ZERO_RESULTS', 'REQUEST_DENIED', 'OVER_QUERY_LIMIT', 'UNKNOWN_ERROR']) {
    test(`geocoding ${status} keeps manual fallback and reports no false success`, async () => {
        const f = fixture();
        await initLocation(f.root, f.load);
        f.maps[0].emit('click', { latLng: { lat: 3.1, lng: 101.6 } });
        f.requests[0].callback([], status);
        await tick();
        assert.match(f.status.textContent, /manual/i);
        assert.doesNotMatch(f.status.textContent, /Location selected/);
        assert.equal(f.fields.address.value, '');
    });
}

test('API/network load failure leaves map hidden and manual entry untouched', async () => {
    const f = fixture();
    await initLocation(f.root, async () => { throw new Error('Synthetic failure'); });
    assert.equal(f.canvas.hidden, true);
    assert.match(f.status.textContent, /billing and browser-key restrictions/);
    assert.equal(f.fields.address.value, 'Manually corrected unit address');
});

test('authentication failure cannot be replaced by late reverse-geocoding success', async () => {
    const f = fixture();
    await initLocation(f.root, f.load);
    f.maps[0].emit('click', { latLng: { lat: 3.1, lng: 101.6 } });
    window.dispatchEvent(new Event('property-maps-unavailable'));
    f.requests[0].callback([result()], 'OK');
    await tick();
    assert.match(f.status.textContent, /Map unavailable/);
    assert.equal(f.canvas.hidden, true);
    assert.equal(f.button.disabled, true);
});

test('script network failure rejects without printing configuration or contacting Google', async () => {
    globalThis.window = new EventTarget();
    globalThis.document = { createElement: () => ({}), head: { append: script => queueMicrotask(() => script.onerror()) } };
    await assert.rejects(loadGoogleMaps('synthetic-test-configuration'), /Map unavailable/);
});
