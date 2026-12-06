# Sign-in wallpapers (gallery) — short design

Date: 2026-12-06 · Size: small change · Approved by the owner in chat ("Yes, build it").

## Why
The owner asked to "enable this to upload new sign in background wallpapers". The Settings › Company › Sign-in screen
"Upload image" button has failed since the November security pass (api/ops.php used an undefined `$fl` after
`sec_upload`, so every upload ended in "Could not save image"). The owner picked a **gallery** over a single photo.

## What the owner sees
- Settings › Company › Sign-in screen becomes **Sign-in wallpapers**: tiles for the built-in **Goldfish tank** and every
  uploaded wallpaper, an **Add wallpapers** button (several files at once), and the tagline field kept as it was.
- Each tile: On/Off switch; photos also have their own **Darkness** (0–80 %) and **Delete** (to the Recycle bin, 72 h).
- The goldfish tank can be switched off, never deleted.
- **Rotation:** each time the sign-in page opens, a device shows the next switched-on wallpaper in turn (its own place
  in the order, kept in the browser), so nobody sees the same one twice in a row. Nothing switched on → the goldfish tank.
- Up to 20 wallpapers. Admin only. The Android app's sign-in page rotates too.

## Constraints
- Sign-in page loads fast on phones: photos are shrunk in the browser before upload (longest side 2560 px, JPEG).
- Uploads go through `sec_upload` (content-checked); files stay in the public `uploads/` folder (needed before sign-in).
- Deletes go through the Recycle bin (project rule).
- No new sign-in steps; the glass card and goldfish stay as they are.

## Approaches (Claude's call; the owner handed over the how)
1. **One row per wallpaper in a new table `login_walls`** — picked: Recycle bin delete/restore works like everything
   else; order and switches are plain columns.
2. List inside the `login` setting (JSON) — simpler, but a delete could not go to the Recycle bin (row-based).
3. One photo, fixed upload only — the owner chose the gallery instead.

## Decided
- Table `login_walls(id, file, shown, dim, added_by, created)`; schema v94; the old single photo (if its file still
  exists) becomes the first wallpaper once. `settings.login` keeps `tagline` + `tank` (1 = goldfish tank in rotation).
- Actions `settings/wall_add` (POST file), `wall_set` ({id, shown?, dim?}; id `tank` for the goldfish), `wall_del` ({id}).
  `upload_bg` / `remove_bg` go away.
- `branding()` returns `{tagline, tank, walls:[{id, url, dim}]}` (switched-on only) for the sign-in page; settings get
  the full list from `settings/walls` (GET).
- Recycle bin learns files in the public uploads folder (`TRASH_PUB_COLS`, `data.pub`), restored to `uploads/`.
- Rotation order: goldfish tank first, then wallpapers oldest → newest. Pure pick in `LG.wallPick` (app53.js, Node-tested);
  the last one shown per browser in localStorage `lgWall`.
- A photo fades in once loaded (the tank's water colour shows meanwhile).

## Not in this change
Drag to reorder; wallpapers by time of day; a schedule.

## Left to the builder
Exact tile styling (Apple-like light theme, monochrome icons, prefix `.swp-`); the goldfish tile's still picture.
