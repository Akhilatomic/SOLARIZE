// Builds renew-back.svg: the back of a silver-frame bifacial panel (144 half-cut cells, 6 x 24), drawn after the owner's reference
// back view (2026-11-28: "back side of the panel is not ok. use this image. use svg formate of panel. near original"). Geometry is
// measured from that picture (panel 260 x 528 px): 9 px frame, 6 cell columns, 12 + 12 rows, a white bus line across the middle with
// three black junction boxes at about 15 %, 47 % and 78 % of the width, mounting holes on the long sides.
// Run: node tools/qm_front/renew-back.js  (writes tools/qm_front/renew-back.svg)
const fs = require('fs');
const W = 260, H = 528, F = 9, G = 2, BUS = 6;
const iw = W - 2 * F, ih = H - 2 * F;
const cw = (iw - 7 * G) / 6;                       // cell width
const half = (ih - BUS) / 2;                       // each half of the panel
const ch = (half - 13 * G) / 12;                   // cell height
const cols = [...Array(6)].map((_, i) => F + G + i * (cw + G));
const rowsTop = [...Array(12)].map((_, j) => F + G + j * (ch + G));
const busY = F + half;
const rowsBot = [...Array(12)].map((_, j) => busY + BUS + G + j * (ch + G));
const r2 = x => Math.round(x * 100) / 100;

let cells = '', chamfers = '';
for (const y of [...rowsTop, ...rowsBot]) for (const x of cols) {
  cells += `<use href="#cell" x="${r2(x)}" y="${r2(y)}"/>`;
}
// the cut corners of the cells show as small light diamonds where four cells meet
for (const rows of [rowsTop, rowsBot]) for (let j = 1; j < rows.length; j++) for (let i = 1; i < 6; i++) {
  const x = cols[i] - G / 2, y = rows[j] - G / 2;
  chamfers += `<path d="M${r2(x)} ${r2(y - 2.4)} L${r2(x + 2.4)} ${r2(y)} L${r2(x)} ${r2(y + 2.4)} L${r2(x - 2.4)} ${r2(y)}Z" fill="#D5DBE5"/>`;
}
const jb = (cx, cable) => {
  const y = busY + BUS / 2;
  let s = '';
  if (cable) s += `<path d="M${cx} ${y + 2} q${cable * 6} 6 ${cable * 22} 6 h${cable * 4}" stroke="#15161A" stroke-width="1.6" fill="none"/>` +
    `<rect x="${cable < 0 ? cx - 34 : cx + 26}" y="${y + 5.6}" width="8" height="3.2" rx="1" fill="#15161A"/>`;
  return s + `<rect x="${cx - 7}" y="${y - 5}" width="14" height="10" rx="1.6" fill="#16171B"/><rect x="${cx - 5}" y="${y - 3.4}" width="10" height="1.2" fill="#2E3036"/>`;
};
const holes = [140, 262, 388].map(y => `<rect x="3.4" y="${y}" width="2.2" height="5" rx="1" fill="#2A2C31"/><rect x="${W - 5.6}" y="${y}" width="2.2" height="5" rx="1" fill="#2A2C31"/>`).join('');

const svg = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${W} ${H}" width="${W * 2}" height="${H * 2}">
<defs>
<linearGradient id="fr" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#A3A8B0"/><stop offset=".35" stop-color="#CFD2D7"/><stop offset="1" stop-color="#ADB2BA"/></linearGradient>
<linearGradient id="cellbg" x1="0" y1="0" x2="1" y2="1" gradientUnits="objectBoundingBox"><stop offset="0" stop-color="#3C4670"/><stop offset=".5" stop-color="#353E64"/><stop offset="1" stop-color="#30385B"/></linearGradient>
<symbol id="cell" overflow="visible">
<rect width="${r2(cw)}" height="${r2(ch)}" fill="url(#cellbg)"/>
${[...Array(14)].map((_, k) => `<rect x="${r2(1.4 + k * (cw - 2.8) / 13)}" y="0" width=".35" height="${r2(ch)}" fill="#7F8BB5" opacity=".22"/>`).join('')}
<rect x="0" y="${r2(ch * .3)}" width="${r2(cw)}" height=".5" fill="#8995BD" opacity=".3"/><rect x="0" y="${r2(ch * .7)}" width="${r2(cw)}" height=".5" fill="#8995BD" opacity=".3"/>
</symbol>
</defs>
<rect x="0" y="0" width="${W}" height="${H}" rx="2" fill="url(#fr)"/>
<rect x=".5" y=".5" width="${W - 1}" height="${H - 1}" rx="2" fill="none" stroke="#9EA3AB"/>
<rect x="${F}" y="${F}" width="${iw}" height="${ih}" fill="#B4BBC9"/>
<rect x="${F}" y="${F}" width="${iw}" height="${ih}" fill="none" stroke="#7E848E" stroke-width=".8"/>
${cells}${chamfers}
<rect x="${F}" y="${r2(busY)}" width="${iw}" height="${BUS}" fill="#F4F6F9"/>
<rect x="${F}" y="${r2(busY + BUS / 2 - .6)}" width="${iw}" height="1.2" fill="#C9CED6"/>
${jb(40, -1)}${jb(122, 0)}${jb(203, 1)}
${holes}
</svg>
`;
fs.writeFileSync(__dirname + '/renew-back.svg', svg);
console.log('renew-back.svg', W, 'x', H, 'cell', r2(cw), 'x', r2(ch));
