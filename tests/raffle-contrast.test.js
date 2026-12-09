import test from 'node:test';
import assert from 'node:assert/strict';
import { raffleStyleVars } from '../resources/js/lib/raffle.js';

function luminance(hex) {
    const components = hex.match(/[0-9a-f]{2}/gi).map((value) => {
        const channel = parseInt(value, 16) / 255;
        return channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
    });

    return 0.2126 * components[0] + 0.7152 * components[1] + 0.0722 * components[2];
}

test('raffle colors use readable text for light and dark custom backgrounds', () => {
    for (const color of ['#33529F', '#B2D6EC', '#000000', '#ffffff', '#777777', '#ff0000']) {
        const vars = raffleStyleVars({ primary_color: color, prize_color: color });
        const text = vars['--raffle-primary-text'];
        const light = Math.max(luminance(color), luminance(text));
        const dark = Math.min(luminance(color), luminance(text));

        assert.ok((light + 0.05) / (dark + 0.05) >= 4.5, `${color} with ${text}`);
        assert.equal(vars['--raffle-prize-text'], text);
        assert.equal(vars['--raffle-primary'], color);
        assert.equal(vars['--raffle-prize'], color);
    }
});
