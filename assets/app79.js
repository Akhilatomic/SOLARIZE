/* The picture of the day (owner 2026-12-24): six calm drawings, assets/dash-bg1..6.svg, behind the greeting on the admin's dashboard
   (app78.js) and behind the sign-in card (app54.js). An element with class "dpic b<n>" shows picture n; its look is in dash.css. */
/* the next one every day, then from the first again. day = 'YYYY-MM-DD' */
function dayPic(day) { return Math.floor(Date.parse(day + 'T00:00:00Z') / 864e5) % 6 + 1; }
/* its mist, water, leaves and birds move slowly: the same file is put in the page as a drawing (dash.css, bp-*). Only on a computer: phones and tablets keep the still picture, and so does a device that asks for less movement, or when the file does not come */
async function picMove(el) {
  const u = (getComputedStyle(el).backgroundImage.match(/url\("?([^")]+)/) || [])[1];
  if (!u || innerWidth < 960 || /Android|iPhone|iPad/i.test(navigator.userAgent) || !matchMedia('(hover:hover) and (pointer:fine)').matches || matchMedia('(prefers-reduced-motion:reduce)').matches) return;
  try { const r = await fetch(u), t = r.ok ? await r.text() : ''; if (t.startsWith('<svg') && el.isConnected) el.innerHTML = t; } catch (e) { }
}
if (typeof module !== 'undefined') module.exports = { dayPic };
