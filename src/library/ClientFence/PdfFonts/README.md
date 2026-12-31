# PDF fonts

TCPDF 7 ships no fonts, so these are the ones it used to bring (TCPDF 6.11.4), in the new format (`K_PATH_FONTS` in load.php):

- DejaVu Sans, FreeSans and FreeSerif, regular and bold: the same font files, converted with
  `vendor/tecnickcom/tc-lib-pdf-font/util/convert.php --type=TrueTypeUnicode --flags=32 --encoding_id=1`.
- `helvetica.json` (metrics only; TCPDF loads it at the start of every document) and `cid0*.json` (Chinese, Japanese and
  Korean, whose letters the PDF reader supplies): the widths of TCPDF 6's
  definitions, the `cid0*` ones with the letter tables of `tc-lib-pdf-font/src/UniToCid.php`.

DejaVu Sans is under `LICENSE-DejaVu.txt`. FreeSans and FreeSerif are under the GPL-3.0-or-later (`LICENSE-FreeFont.txt`)
with the font exception: a document that uses or embeds these fonts is not covered by the GPL for that reason.
