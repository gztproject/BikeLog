#!/usr/bin/env bash
# Draws the icons a phone shows for BikeLog and for refuelling a vehicle: public/img/app/.
# The results are in git; run it again after changing the drawing or the colours of the vehicles.
# Needs php, inkscape and ImageMagick.
set -euo pipefail
cd "$(dirname "$0")/.."

out=public/img/app
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
mkdir -p "$out"

# A phone cuts an icon to its own shape, so the ground reaches the edges and the drawing stays inside the middle 80 %.
shrink() {
	local drawing=$1 name=$2 size
	shift 2
	for size in "$@"; do
		convert "$drawing" -resize "${size}x${size}" -strip -define png:compression-level=9 "$out/$name-$size.png"
	done
}

# The app: the engine of the favicon, without its ring. Enlarged first, so that its edges stay sharp.
convert public/favicon.png -background white -alpha remove -alpha off -colorspace Gray \
	-filter Lanczos -resize 1224x1224 -blur 0x3 -level 42%,58% "$work/engine.png"
convert -size 1224x1224 xc:black -fill white -draw 'circle 612,612 612,130' "$work/disc.png"
convert "$work/engine.png" "$work/disc.png" -compose multiply -composite \
	-colorspace sRGB -type TrueColor +level-colors '#1d1b22,#ffffff' "$work/app.png"
shrink "$work/app.png" icon 180 192 512

# Refuelling: a pump on the colour of each vehicle.
php -r 'require "vendor/autoload.php"; foreach (App\Bike\VehicleColour::HEX as $number => [$ground]) { echo $number, " ", $ground, "\n"; }' |
	while read -r number ground; do
		sed "s/COLOUR/$ground/" assets/icons/refuel.svg > "$work/refuel.svg"
		inkscape "$work/refuel.svg" --export-type=png --export-width=512 --export-filename="$work/refuel.png" < /dev/null 2> /dev/null
		shrink "$work/refuel.png" "refuel-$number" 96 180 192 512
	done
