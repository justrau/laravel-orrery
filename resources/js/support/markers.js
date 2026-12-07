/**
 * The rules of the deploy and restart markers that the charts, the
 * Overview and the inspectors name. Pure, so Node can test them
 * (tests/js/markers.test.js).
 */

/** The name of a marker: "Restart requested", or "Deploy" plus its label. */
export function markerName(marker) {
    if (!marker) return '';

    return marker.kind === 'deploy'
        ? ['Deploy', marker.label].filter(value => typeof value === 'string' && value !== '').join(' ')
        : 'Restart requested';
}
