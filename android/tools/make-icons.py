#!/usr/bin/env python3
"""Erzeugt die Launcher-Symbole der App aus dem Logo (wird vom Workflow vor dem Gradle-Build aufgerufen).

Quelle ist android/branding/logo.png, falls vorhanden (quadratisch, am besten 1024 x 1024 mit transparentem Hintergrund),
sonst das Emblem aus web/public/logo.svg. Die erzeugten Dateien liegen in res/drawable-xxxhdpi und werden nicht eingecheckt.
Lokaler Build: pip install pillow && python3 android/tools/make-icons.py
"""
import base64
import io
import re
from pathlib import Path

from PIL import Image

ROOT = Path(__file__).resolve().parents[2]
OUT = ROOT / "android/app/src/main/res/drawable-xxxhdpi"
BG = (5, 8, 15, 255)


def load() -> Image.Image:
    big = ROOT / "android/branding/logo.png"
    if big.is_file():
        img = Image.open(big).convert("RGBA")
    else:
        svg = (ROOT / "web/public/logo.svg").read_text()
        m = re.search(r"base64,([A-Za-z0-9+/=]+)", svg)
        if not m:
            raise SystemExit("Kein eingebettetes Logo in web/public/logo.svg gefunden")
        img = Image.open(io.BytesIO(base64.b64decode(m.group(1)))).convert("RGBA")
    side = max(img.size)
    if img.size[0] != img.size[1]:
        sq = Image.new("RGBA", (side, side), (0, 0, 0, 0))
        sq.alpha_composite(img, ((side - img.size[0]) // 2, (side - img.size[1]) // 2))
        img = sq
    return img


def emblem(logo: Image.Image, canvas: int, share: float) -> Image.Image:
    side = int(canvas * share)
    e = logo.resize((side, side), Image.LANCZOS)
    c = Image.new("RGBA", (canvas, canvas), (0, 0, 0, 0))
    off = (canvas - side) // 2
    c.alpha_composite(e, (off, off))
    return c


def main() -> None:
    logo = load()
    OUT.mkdir(parents=True, exist_ok=True)
    # Adaptives Symbol (Android 8 und neuer): Vordergrund 432 px, das Emblem bleibt in der sicheren Zone.
    emblem(logo, 432, 0.62).save(OUT / "ic_gunsession_foreground.png", optimize=True)
    # Klassisches Symbol (Android 7): Emblem auf dunklem Grund.
    legacy = Image.new("RGBA", (192, 192), BG)
    legacy.alpha_composite(emblem(logo, 192, 0.88))
    legacy.convert("RGB").save(OUT / "ic_gunsession.png", optimize=True)
    print("Symbole erzeugt in", OUT)


if __name__ == "__main__":
    main()
