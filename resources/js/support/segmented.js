/**
 * The press rule of Segmented (components/ui/Segmented.vue).
 * Pure, so Node can test it (tests/js/segmented.test.js).
 *
 * An option is {key, label?}; `key` is a text or a number.
 */

/**
 * The buttons of a switch: [{key, label, active}]. Only the option whose key
 * is the value (strictly equal) is pressed; a value that matches no option
 * presses none, never the first one. An option without a label shows its key.
 */
export function segmentItems(options, value) {
    if (!Array.isArray(options)) return [];

    return options.map(option => ({
        key: option.key,
        label: typeof option.label === 'string' ? option.label : String(option.key),
        active: option.key === value,
    }));
}
