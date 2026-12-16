const DEFAULT_CENTER = { lat: 4.2105, lng: 101.9758 };
let apiPromise;

export function coordinates(latitude, longitude) {
    if (latitude === null || longitude === null || latitude === undefined || longitude === undefined
        || String(latitude).trim() === '' || String(longitude).trim() === '') return null;
    const lat = Number(latitude), lng = Number(longitude);
    return Number.isFinite(lat) && Number.isFinite(lng) && Math.abs(lat) <= 90 && Math.abs(lng) <= 180 ? { lat, lng } : null;
}

export function structuredAddress(result) {
    const components = result.address_components ?? [];
    const part = (...types) => types.map(type => components.find(component => component.types?.includes(type))?.long_name).find(Boolean) ?? '';
    const street = [part('street_number'), part('route')].filter(Boolean).join(' ');
    return {
        address: street || result.formatted_address || part('premise') || '',
        city: part('locality', 'postal_town', 'administrative_area_level_2', 'sublocality_level_1', 'sublocality'),
        state: part('administrative_area_level_1'),
        postcode: /^\d{5}$/.test(part('postal_code')) ? part('postal_code') : '',
    };
}

export function geocodingError(status) {
    if (status === 'ZERO_RESULTS') return 'No matching address was found. Try a more specific address or enter it manually.';
    if (status === 'REQUEST_DENIED') return 'Address lookup was denied. The site owner should check enabled APIs, billing and browser-key restrictions. Manual entry remains available.';
    if (status === 'OVER_QUERY_LIMIT') return 'Address lookup quota is unavailable. Please try later or enter the address manually.';
    return 'Address lookup failed. Check your connection or enter the address manually.';
}

export function loadGoogleMaps(key) {
    if (!key) return Promise.reject(new Error('Map is not configured.'));
    if (apiPromise) return apiPromise;
    apiPromise = new Promise((resolve, reject) => {
        const fail = () => {
            window.dispatchEvent(new Event('property-maps-unavailable'));
            reject(new Error('Map unavailable.'));
        };
        const timeout = setTimeout(fail, 15000);
        window.gm_authFailure = () => { clearTimeout(timeout); fail(); };
        window.smartRentalMapsReady = () => { clearTimeout(timeout); resolve(window.google.maps); };
        const script = document.createElement('script');
        const params = new URLSearchParams({ key, v: 'weekly', loading: 'async', callback: 'smartRentalMapsReady', language: 'en', region: 'MY' });
        script.src = `https://maps.googleapis.com/maps/api/js?${params}`;
        script.async = true;
        script.onerror = () => { clearTimeout(timeout); fail(); };
        document.head.append(script);
    });
    return apiPromise;
}

export async function initLocation(root, load = loadGoogleMaps) {
    const editable = root.dataset.editable === 'true';
    const form = root.closest('form');
    const canvas = root.querySelector('[data-location-canvas]');
    const status = root.querySelector('[data-location-status]');
    const search = root.querySelector('[data-location-search]');
    const button = root.querySelector('[data-location-search-button]');
    const results = root.querySelector('[data-location-results]');
    const fields = editable ? Object.fromEntries(['address', 'city', 'state', 'postcode', 'latitude', 'longitude'].map(name => [name, form.elements.namedItem(name)])) : {};
    const position = () => editable ? coordinates(fields.latitude.value, fields.longitude.value) : coordinates(root.dataset.latitude, root.dataset.longitude);
    let failed = false;
    const message = text => { if (!failed) status.textContent = text; };
    const unavailable = () => {
        failed = true;
        canvas.hidden = true;
        if (button) button.disabled = true;
        if (search) search.disabled = true;
        status.textContent = 'Map unavailable. Check connection, enabled APIs, billing and browser-key restrictions.' + (editable ? ' Enter the address and coordinates manually below.' : ' The written property address remains available.');
    };
    if (!editable && !position()) { message('No valid location coordinates have been saved for this property.'); return; }
    if (!root.dataset.browserKey) {
        message('Map unavailable: Google Maps is not configured.' + (editable ? ' Enter the address and coordinates manually below.' : ' The written property address remains available.'));
        return;
    }
    window.addEventListener('property-maps-unavailable', unavailable);
    try {
        const api = await load(root.dataset.browserKey);
        const [{ Map }, { AdvancedMarkerElement }] = await Promise.all([api.importLibrary('maps'), api.importLibrary('marker')]);
        if (failed) return;
        const initial = position();
        canvas.hidden = false;
        const map = new Map(canvas, { center: initial ?? DEFAULT_CENTER, zoom: initial ? 16 : 6, mapId: root.dataset.mapId,
            streetViewControl: false, mapTypeControl: false, clickableIcons: false, gestureHandling: 'cooperative' });
        const marker = new AdvancedMarkerElement({ map, position: initial ?? undefined, gmpDraggable: editable, title: editable ? 'Drag to choose the property location' : 'Saved property location' });
        if (!editable) { message('Saved property location — marker is read-only.'); return; }
        const { Geocoder } = await api.importLibrary('geocoding');
        if (failed) return;
        const geocoder = new Geocoder();
        let sequence = 0;
        let revision = 0;
        const clearResults = () => results.replaceChildren();
        const setPosition = point => {
            marker.position = point;
            map.panTo(point);
            fields.latitude.value = point.lat.toFixed(7);
            fields.longitude.value = point.lng.toFixed(7);
        };
        const fillAddress = result => {
            const address = structuredAddress(result);
            for (const [name, value] of Object.entries(address)) fields[name].value = value;
            message('Location selected. Review and correct the address before saving.' + (Object.values(address).some(value => !value) || result.partial_match ? ' Some address details are incomplete or approximate.' : ''));
        };
        const geocode = request => new Promise((resolve, reject) => {
            const timeout = setTimeout(() => reject('NETWORK_ERROR'), 15000);
            geocoder.geocode(request, (items, state) => {
                clearTimeout(timeout);
                if (state === 'OK' && items?.length) resolve(items);
                else reject(state);
            });
        });
        const select = async raw => {
            const point = coordinates(typeof raw?.lat === 'function' ? raw.lat() : raw?.lat, typeof raw?.lng === 'function' ? raw.lng() : raw?.lng);
            if (!point) { message('Invalid coordinates. Enter latitude between -90 and 90, and longitude between -180 and 180.'); return; }
            const ticket = ++sequence, edited = revision;
            clearResults();
            setPosition(point);
            for (const name of ['address', 'city', 'state', 'postcode']) fields[name].value = '';
            message('Looking up the selected location. You can complete the address manually.');
            try {
                const items = await geocode({ location: point });
                if (ticket !== sequence || failed) return;
                if (edited !== revision) { message('Your manual edits were kept. Review the address for the selected coordinates.'); return; }
                fillAddress(items[0]);
            } catch (error) { if (ticket === sequence) message(geocodingError(error)); }
        };
        map.addListener('click', event => { void select(event.latLng); });
        marker.addEventListener('gmp-dragend', () => { void select(marker.position); });
        for (const field of Object.values(fields)) field.addEventListener('input', () => { revision++; });
        for (const field of [fields.latitude, fields.longitude]) field.addEventListener('change', () => {
            sequence++;
            clearResults();
            const point = position();
            marker.position = point ?? undefined;
            if (point) map.panTo(point);
            message(point ? 'Coordinates updated manually. Review the address to match; no address fields were overwritten.' : 'Enter both valid coordinates or leave both blank.');
        });
        const findAddress = async () => {
            const address = search.value.trim();
            const ticket = ++sequence;
            clearResults();
            if (!address || address.length > 255) { message('Enter an address of up to 255 characters.'); return; }
            message('Searching for addresses…');
            try {
                const items = await geocode({ address, region: 'my', componentRestrictions: { country: 'MY' } });
                if (ticket !== sequence || failed) return;
                for (const item of items) {
                    const choice = document.createElement('button');
                    choice.type = 'button';
                    choice.className = 'list-group-item list-group-item-action text-break';
                    choice.textContent = (item.formatted_address || 'Unnamed location') + (item.partial_match ? ' (approximate — review carefully)' : '');
                    choice.addEventListener('click', () => {
                        if (ticket !== sequence || failed) return;
                        const point = coordinates(item.geometry?.location?.lat(), item.geometry?.location?.lng());
                        if (!point) { message('This result has invalid coordinates. Choose another result or enter them manually.'); return; }
                        sequence++;
                        clearResults();
                        setPosition(point);
                        map.setZoom(16);
                        fillAddress(item);
                    });
                    results.append(choice);
                }
                message('Choose an address result to set the property location.');
            } catch (error) { if (ticket === sequence) message(geocodingError(error)); }
        };
        search.disabled = false;
        button.disabled = false;
        button.addEventListener('click', () => { void findAddress(); });
        search.addEventListener('keydown', event => { if (event.key === 'Enter') { event.preventDefault(); void findAddress(); } });
        message(initial ? 'Saved location loaded. Choose a new location only if you want to replace its address.' : 'Choose a location on the Malaysia map, or search an address. Manual entry is also available.');
    } catch { unavailable(); }
}

if (typeof document !== 'undefined') {
    document.querySelectorAll('[data-property-location]').forEach(root => { void initLocation(root); });
}
