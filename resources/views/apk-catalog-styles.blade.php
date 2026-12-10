<style>
    .catalog {
        --ink: #122039;
        --muted: #516077;
        --line: #dde5ed;
        --accent: #087d81;
        margin: 0;
        color: var(--ink);
        background: #fff;
        font: 16px/1.5 system-ui, -apple-system, "Segoe UI", sans-serif;
    }
    .catalog *, .catalog *::before, .catalog *::after { box-sizing: border-box; }
    .catalog :where(h1, h2, h3, h4, p, dl, dd, ul, figure, form) { margin: 0; }
    .catalog :focus-visible { outline: 2px solid var(--accent); outline-offset: 3px; }
    .catalog-header { border-bottom: 1px solid var(--line); }
    .catalog-header-inner, .catalog-main { width: min(100%, 896px); margin-inline: auto; padding-inline: 20px; }
    .catalog-header-inner { display: flex; gap: 12px; align-items: center; justify-content: space-between; min-height: 64px; }
    .catalog-logo { display: block; width: 118px; height: 32px; object-fit: contain; }
    .catalog-main { padding-block: 26px 36px; }
    .catalog-button {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-height: 40px;
        padding: 8px 16px;
        border: 1px solid transparent;
        border-radius: 999px;
        font: 650 14px/1.3 system-ui, sans-serif;
        text-decoration: none;
        white-space: nowrap;
        cursor: pointer;
    }
    .catalog-button-primary { color: #fff; background: var(--accent); }
    .catalog-button-primary:hover { background: #06686c; }
    .catalog-button-outline { color: var(--ink); background: #fff; border-color: var(--line); }
    .catalog-button-outline:hover { background: #f2f7f7; }
    .catalog-button-full { width: 100%; }
    .catalog-hero { display: flex; gap: 16px; align-items: flex-start; }
    .catalog-icon { display: block; flex: none; width: 92px; height: 92px; border-radius: 23%; }
    .catalog-app { min-width: 0; }
    .catalog-title { font-size: clamp(28px, 5vw, 48px); line-height: 1.1; letter-spacing: -.04em; }
    .catalog-subtitle { margin-top: 6px; color: var(--muted); font-size: 14px; line-height: 1.4; }
    .catalog-actions { display: flex; align-items: center; flex-wrap: wrap; gap: 7px 12px; margin-top: 12px; }
    .catalog-version, .catalog-shot-note, .catalog-stat-label { color: var(--muted); font-size: 12px; }
    .catalog-unavailable { margin-top: 12px; color: var(--muted); font-size: 14px; }
    .catalog-stats { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); margin-top: 24px; padding: 13px 0; border-block: 1px solid var(--line); text-align: center; }
    .catalog-stat { display: flex; flex-direction: column-reverse; gap: 3px; padding: 2px 2px; }
    .catalog-stat + .catalog-stat { border-left: 1px solid var(--line); }
    .catalog-stat-value { font-size: 17px; font-weight: 650; font-variant-numeric: tabular-nums; }
    .catalog-previews, .catalog-versions { margin-top: 26px; }
    .catalog-heading { font-size: 21px; line-height: 1.25; letter-spacing: -.02em; }
    .catalog-gallery { display: flex; gap: 12px; list-style: none; margin-top: 12px; padding: 1px 1px 8px; overflow-x: auto; scroll-snap-type: x mandatory; }
    .catalog-shot { flex: 0 0 min(62vw, 220px); scroll-snap-align: start; }
    .catalog-shot-link { display: block; overflow: hidden; border: 1px solid var(--line); border-radius: 16px; background: #f5f8fa; }
    .catalog-shot-image { display: block; width: 100%; height: auto; }
    .catalog-shot-caption { margin-top: 6px; font-size: 14px; font-weight: 550; }
    .catalog-shot-note { margin-top: 4px; }
    .catalog-about, .catalog-footer { margin-top: 26px; padding-top: 20px; border-top: 1px solid var(--line); }
    .catalog-description { max-width: 64ch; margin-top: 8px; color: var(--muted); }
    .catalog-release-list { display: grid; gap: 12px; margin-top: 14px; }
    .catalog-release, .catalog-empty, .catalog-login { padding: 18px; border: 1px solid var(--line); border-radius: 16px; }
    .catalog-release-top, .catalog-pagination { display: flex; justify-content: space-between; flex-wrap: wrap; align-items: flex-start; gap: 12px; }
    .catalog-release-title { font-size: 17px; }
    .catalog-latest { display: inline-block; margin-left: 5px; padding: 2px 8px; border-radius: 99px; color: #075f62; background: #e6f4f2; font-size: 12px; }
    .catalog-release-meta, .catalog-release-date, .catalog-release-notes, .catalog-empty, .catalog-footer { color: var(--muted); font-size: 14px; }
    .catalog-release-meta, .catalog-release-date { margin-top: 4px; }
    .catalog-release-notes-title { margin-top: 14px; font-size: 14px; }
    .catalog-release-notes { margin-top: 4px; white-space: pre-wrap; overflow-wrap: anywhere; }
    .catalog-pagination { margin-top: 16px; font-size: 14px; }
    .catalog-pagination a { color: #075f62; }
    .catalog-pagination-current { color: var(--muted); }
    .catalog-login { width: min(100%, 420px); margin: 14px auto 0; padding: 24px; }
    .catalog-login-icon { width: 64px; height: 64px; display: block; margin-bottom: 16px; border-radius: 16px; }
    .catalog-login-title { font-size: 25px; line-height: 1.2; letter-spacing: -.02em; }
    .catalog-login-intro { margin-top: 9px; color: var(--muted); font-size: 14px; }
    .catalog-login-form { display: grid; gap: 10px; margin-top: 20px; }
    .catalog-label { font-size: 14px; font-weight: 650; }
    .catalog-input { width: 100%; min-height: 44px; padding: 8px 12px; border: 1px solid #bac7d5; border-radius: 10px; color: var(--ink); font: inherit; }
    .catalog-error { color: #a71923; font-size: 14px; }
    @media (min-width: 640px) {
        .catalog-header-inner, .catalog-main { padding-inline: 32px; }
        .catalog-main { padding-top: 38px; }
        .catalog-hero { gap: 24px; }
        .catalog-icon { width: 120px; height: 120px; }
        .catalog-subtitle { font-size: 16px; }
        .catalog-gallery { gap: 16px; }
        .catalog-shot { flex-basis: 230px; }
        .catalog-login { padding: 32px; }
    }
</style>
