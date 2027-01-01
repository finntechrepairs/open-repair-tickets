# Fonts for the PDF invoices

Noto Sans and Noto Sans Arabic, in regular and bold, from <https://github.com/notofonts/notofonts.github.io>. They are shared under the SIL Open Font License, in `OFL.txt`. The rest of this project is under the MIT licence.

They are cut down to Latin, Greek, Cyrillic and Arabic letters, numbers, punctuation and currency signs, without hinting or layout tables, using `pyftsubset` from [fontTools](https://github.com/fonttools/fonttools). The drawings of the letters are unchanged.

To add another script, put a regular and a bold TrueType font here and add their names to `Pdf::FONTS` in `lib/pdf.php`. Letters that have to join up or stack, as in Hindi or Thai, would need more than that.
