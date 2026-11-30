const fs = require('fs');
const content = fs.readFileSync('assets/js/floorplan.js', 'utf8');

const match = content.match(/const STI_MARIKINA_TEMPLATES = ({[\s\S]*?\n      };)/);
if (!match) {
    console.error('Could not extract STI_MARIKINA_TEMPLATES');
    process.exit(1);
}

let tmplCode = match[1];
let templates = eval('(' + tmplCode.replace(/;$/, '') + ')');

const keys = Object.keys(templates);
const result = {
    keys,
    counts: {},
    hasFurniture: {},
    hasExit: {},
    inBounds: {}
};

keys.forEach(k => {
    const t = templates[k];
    result.counts[k] = t.items.length;
    result.hasFurniture[k] = t.items.some(i => i.label && (i.label.includes('Desk') || i.label.includes('PC') || i.label.includes('Stage') || i.label.includes('Table') || i.label.includes('Booth')));
    result.hasExit[k] = t.items.some(i => i.label && (i.label.includes('Exit') || i.label.includes('Entrance') || i.label.includes('Gate')));
    result.inBounds[k] = t.items.every(i => i.x >= 0 && i.y >= 0 && (i.x + (i.w || 0)) <= 720 && (i.y + (i.h || 0)) <= 480);
});

console.log(JSON.stringify(result));
