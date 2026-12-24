#!/usr/bin/env python3
"""Builds the intro site (docs/) in every language from template.html + i18n/<lang>.json.

    python3 docs-src/build.py

English goes to docs/index.html, the others to docs/<lang>/index.html.
"""
import html
import json
import re
from pathlib import Path

SRC = Path(__file__).resolve().parent
DOCS = SRC.parent / "docs"
SITE = "https://c-panel.ariya-tech.net/"
LANGS = [("en", "English", "ltr"), ("ar", "العربية", "rtl"), ("fa", "فارسی", "rtl"), ("tr", "Türkçe", "ltr")]
SOCIAL_CLASS = {"GitHub": "gh", "Facebook": "fb", "X": "x", "Instagram": "ig", "LinkedIn": "li", "TikTok": "tt"}
SOCIAL_HANDLE = {"GitHub": "Ariya-Tech-Net", "Facebook": "AriyaTech", "X": "@AriyaTechNet",
                 "Instagram": "@ariya_tech_net", "LinkedIn": "ariya-tech", "TikTok": "@AriyaTech_Net"}

assets = json.loads((SRC / "assets.json").read_text())
btn = json.loads((SRC / "btn-icons.json").read_text())
css = (SRC / "site.css").read_text()
template = (SRC / "template.html").read_text()


def page(code, dir_):
    t = json.loads((SRC / "i18n" / f"{code}.json").read_text())
    base = "" if code == "en" else "../"
    url = SITE if code == "en" else f"{SITE}{code}/"

    cards = "\n".join(
        f'    <div class="card"><div class="ic">{icon}</div><h3>{h}</h3><p>{p}</p></div>'
        for icon, (h, p) in zip(assets["icons"], t["cards"]))
    facts = "\n".join(f'    <div class="fact"><b>{b}</b><span>{s}</span></div>' for b, s in t["facts"])
    ticks = "\n".join(f"      <li><b>{b}</b> {s}</li>" for b, s in t["ticks"])
    faq = "\n".join(f"  <details><summary>{q}</summary><p>{a}</p></details>" for q, a in t["faq"])
    footer_social = "\n".join(
        f'    <a href="{href}" aria-label="{name}" title="{name}">{svg}</a>' for href, name, svg in assets["social"])
    follow = "\n".join(
        f'    <a class="{SOCIAL_CLASS[name]}" href="{href}" target="_blank" rel="noopener">{svg}{name}<span>{SOCIAL_HANDLE[name]}</span></a>'
        for href, name, svg in assets["social"])
    langs = "\n".join(
        f'<option value="{"" if c == "en" else c + "/"}"{" selected" if c == code else ""}>{n}</option>'
        for c, n, _ in LANGS)
    alternates = "\n".join(
        f'<link rel="alternate" hreflang="{c}" href="{SITE if c == "en" else SITE + c + "/"}">' for c, _, _ in LANGS)
    steps = "\n".join(
        f'    <div class="step"><div><h3>{h}</h3>{f"<p>{p}</p>" if p else ""}\n<pre><button class="copy">{t["copy"]}</button>{cmd}</pre></div></div>'
        for (h, p), cmd in zip(t["steps"], [
            "git clone https://github.com/Ariya-Tech-Net/Ariya-Cpanel.git /var/www/sites/cpanel\ncd /var/www/sites/cpanel",
            "cp server/panel.env.example server/panel.env\nnano server/panel.env",
            "sudo bash server/setup-root.sh",
            "bash server/deploy.sh"]))

    values = {
        "lang": code, "dir": dir_, "base": base, "url": url, "site": SITE, "css": css,
        "alternates": alternates, "langs": langs, "cards": cards, "facts": facts, "ticks": ticks,
        "faq": faq, "footer_social": footer_social, "follow": follow, "steps": steps,
        "gh_icon": btn["gh"], "dl_icon": btn["dl"],
        "tour": json.dumps(t["tour"], ensure_ascii=False),
        "copy_js": json.dumps(t["copy"], ensure_ascii=False),
        "copied_js": json.dumps(t["copied"], ensure_ascii=False),
    }
    for k, v in t.items():
        if isinstance(v, str):
            values[k] = v
    out = re.sub(r"\{\{(\w+)\}\}", lambda m: values[m.group(1)], template)
    left = re.findall(r"\{\{\w+\}\}", out)
    assert not left, left
    dest = DOCS / ("index.html" if code == "en" else f"{code}/index.html")
    dest.parent.mkdir(exist_ok=True)
    dest.write_text(out)
    print(dest.relative_to(DOCS.parent), len(out))


for code, _, dir_ in LANGS:
    page(code, dir_)
