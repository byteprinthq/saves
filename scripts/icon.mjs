// art/icon.svg becomes art/icon.png (512 px), which the panel, byp and GitHub show.
import { readFileSync, writeFileSync } from 'node:fs';
import { Resvg } from '@resvg/resvg-js';

writeFileSync('art/icon.png', new Resvg(readFileSync('art/icon.svg', 'utf8'), { fitTo: { mode: 'width', value: 512 } }).render().asPng());
