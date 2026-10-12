#!/bin/sh
# Stand-in for the tesseract CLI in tests (config curriculum.ocr_tools.tesseract).
# The "image" is a text file: FORMULA → a clear math page full of "=",
# BLURRY → prose read with low confidence, anything else → clear prose.
if [ "$1" = "--list-langs" ]; then
  echo 'List of available languages in "/fake/tessdata/" (3):'
  echo aze; echo eng; echo rus
  exit 0
fi
img="$1"
if grep -q FORMULA "$img"; then
  conf=82
  words="Tənlikləri həll edin və yoxlayın: x + 2 = 5, 3x − 7 = 11, 2(x + 1) = 8, x/4 + 3 = 9, 5x = 25, x² − 9 = 0 və 7 − x = 2 bərabərliyini yoxlayın."
elif grep -q BLURRY "$img"; then
  conf=41
  words="Bu sohifo zoif oxunur vo horflor qarisir, cumlolor yarimcig qalir vo sozlor bir-birino yapisir, natural odadlor sayma."
else
  conf=93
  words="Natural ədədlər sayma zamanı istifadə olunur. Bu mətn aydın oxunur və burada heç bir düstur yoxdur, yalnız izah var."
fi
printf 'level\tpage_num\tblock_num\tpar_num\tline_num\tword_num\tleft\ttop\twidth\theight\tconf\ttext\n'
printf '1\t1\t0\t0\t0\t0\t0\t0\t100\t100\t-1\t\n'
i=0
for w in $words; do
  i=$((i+1))
  printf '5\t1\t1\t1\t1\t%d\t0\t0\t10\t10\t%s\t%s\n' "$i" "$conf" "$w"
done
