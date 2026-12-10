#!/usr/bin/env python3
"""Fit the existing official logo without cropping, stretching or recoloring it."""
from pathlib import Path
from PIL import Image
root = Path(__file__).resolve().parents[3]
source = Image.open(root / 'frontend/apps/public-site/public/brand/gym-park-logo-dark.png').convert('RGBA')
res = Path(__file__).resolve().parents[1] / 'app/src/main/res'
for path, size, logo_size, background in [
    ('mipmap-xxxhdpi/ic_launcher.png', 192, 150, (0,0,0,255)),
    ('drawable-nodpi/ic_launcher_foreground.png', 432, 240, (0,0,0,0)),
    ('drawable-nodpi/splash_logo.png', 640, 480, (0,0,0,255)),
]:
    canvas = Image.new('RGBA', (size, size), background)
    logo = source.copy(); logo.thumbnail((logo_size, logo_size), Image.Resampling.LANCZOS)
    canvas.alpha_composite(logo, ((size-logo.width)//2, (size-logo.height)//2))
    target = res / path; target.parent.mkdir(parents=True, exist_ok=True); canvas.save(target)
