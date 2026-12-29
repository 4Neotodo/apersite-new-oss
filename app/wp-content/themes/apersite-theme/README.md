# Apersite Theme

The theme owns presentation only. `apersite-core` remains the authority for Album, Media and Comment data.

G3B provides:

- the fixed source-controlled logo and extracted visual tokens;
- header, three-level WordPress navigation and footer structure;
- keyboard, pointer and touch menu disclosure;
- a work-first homepage media stage with fade, pause/play, swipe and fullscreen;
- a compatibility fallback query of at most eight published albums.

G3C adds:

- the canonical-order L1 album wall with 4/3/2/1 responsive columns;
- a current-page L2 dialog with one history state, focus trap/restore and 3000ms fade slideshow;
- an L3 Fullscreen state with 2000ms idle chrome, caption, keyboard and touch recovery;
- native video controls with manual poster, lazy source loading and deterministic stop/reset;
- fixed SVG controls and local browser evidence for desktop, tablet and mobile states.

G3D adds:

- a draggable/collapsible desktop image-comment panel and mobile bottom drawer;
- the stable `/comments/` aggregate stream and site-comment composer;
- plain-text rendering, one-level quote replies, and media jump links through the core REST API.

P3-009A freezes the homepage selection as an ordered plugin-owned list of
`asset_id + album_slug` references. The same attachment remains the only media
source while the homepage and albums reference it independently. The historical
album-cover query remains available only when an environment has no explicit
selection. Integrations can still use `apersite_home_featured_query_args` or
`apersite_home_featured_items` without moving canonical content fields into the
theme.

Storage delivery remains a later increment.
