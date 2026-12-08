# Theme fonts

The theme bundles its fonts, so pages render the same when Google Fonts is unreachable.
That matters most under Safe Exam Browser and on the lab network.
The `@font-face` rules are in `scss/ctas/_fonts.scss`.

- **Inter**: the variable font from Google Fonts, in its latin, latin-ext and vietnamese subsets. SIL Open Font License 1.1.
- **Material Symbols Rounded**: only the icons listed in `MaterialSymbolsRounded-icons.txt`, with weight 400 and FILL from 0 to 1. Apache License 2.0.

## Adding an icon

A ligature that isn't in the subset renders as its name in plain text.
So when you add an icon to `classes/output/icon_system_fontawesome.php` or `scss/ctas/_icons.scss`, add its name to `MaterialSymbolsRounded-icons.txt` and download the subset again:

```sh
names=$(sort -u MaterialSymbolsRounded-icons.txt | paste -sd, -)
ua='Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36'
css=$(curl -s -A "$ua" "https://fonts.googleapis.com/css2?family=Material+Symbols+Rounded:opsz,wght,FILL,GRAD@20..48,400,0..1,0&icon_names=$names&display=block")
curl -s -o MaterialSymbolsRounded.woff2 "$(printf '%s' "$css" | grep -oE 'https://fonts.gstatic.com/[^)]+')"
```

The names must be in alphabetical order, which `sort` takes care of.
