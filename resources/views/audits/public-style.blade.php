    <style>
        :root { --surface: #fcfcfb; --card: #ffffff; --ink: #0b0b0b; --ink2: #52514e; --muted: #8a8984; --line: #e6e5e0; --brand: {{ $brand['color'] }}; --bad: #b42f2f; }
        * { box-sizing: border-box; }
        body { font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: var(--ink); background: var(--surface); margin: 0; font-size: 15px; line-height: 1.55; }
        .wrap { max-width: 640px; margin: 0 auto; padding: 32px 20px 60px; }
        h1 { font-size: 28px; line-height: 1.2; margin: 0 0 8px; }
        .muted { color: var(--muted); } .ink2 { color: var(--ink2); }
        .logo { max-height: 44px; max-width: 200px; margin-bottom: 10px; }
        .card { background: var(--card); border: 1px solid var(--line); border-radius: 12px; padding: 20px; margin-top: 18px; }
        label { display: block; font-weight: 600; font-size: 14px; margin: 14px 0 4px; }
        input[type=text], input[type=email], input[type=tel] { width: 100%; padding: 10px 11px; border: 1px solid var(--line); border-radius: 8px; font: inherit; background: #fff; }
        .row { display: grid; gap: 0 12px; grid-template-columns: 1fr 1fr; }
        @media (max-width: 560px) { .row { grid-template-columns: 1fr; } }
        .check { display: flex; gap: 9px; align-items: flex-start; font-weight: 400; margin-top: 18px; }
        .check input { margin-top: 4px; }
        .btn { display: inline-block; margin-top: 18px; padding: 11px 20px; border-radius: 8px; background: var(--brand); color: #fff; border: 0; font: inherit; font-weight: 600; cursor: pointer; }
        .err { color: var(--bad); font-size: 13px; margin-top: 3px; }
        .ok { border-left: 4px solid var(--brand); }
        .hp { position: absolute; left: -9999px; width: 1px; height: 1px; overflow: hidden; }
        ul { margin: 10px 0 0; padding-left: 20px; } li { margin: 3px 0; }
        .btn.ghost { background: transparent; color: var(--ink); border: 1px solid var(--line); }
        .sev { display: inline-block; min-width: 64px; font-size: 12px; font-weight: 600; border-radius: 99px; padding: 1px 9px; border: 1px solid var(--line); text-align: center; }
        .sev.pilne { color: var(--bad); border-color: var(--bad); }
        .finding { border-top: 1px solid var(--line); padding: 12px 0; } .finding:first-of-type { border-top: 0; }
        .finding p { margin: 4px 0 0; }
        .packs { display: grid; gap: 12px; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); margin-top: 12px; }
        .pack { border: 1px solid var(--line); border-radius: 10px; padding: 14px; cursor: pointer; margin: 0; font-weight: 400; }
        .pack:has(input:checked) { border-color: var(--brand); box-shadow: 0 0 0 1px var(--brand); }
        .pack b { display: block; } .pack .price { font-size: 18px; font-weight: 700; }
        textarea { width: 100%; padding: 10px 11px; border: 1px solid var(--line); border-radius: 8px; font: inherit; }
        h2 { font-size: 19px; margin: 0 0 6px; } .score { font-size: 34px; font-weight: 700; line-height: 1.1; }
        a { color: var(--brand); }
        .foot { margin-top: 24px; font-size: 13px; }
    </style>
