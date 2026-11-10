pylibs.zip — pure-Python wheels unpacked and re-zipped (imported via zipimport inside Jobe runs, which
already have pandas/numpy/matplotlib but not these): openpyxl 3.1.5, et_xmlfile 2.0.0, xlrd 2.0.2,
xlsxwriter 3.3.1. Pure Python only — Jobe nodes are mixed x86/ARM, so no C extensions here.
Rebuild: pip download --no-deps --only-binary=:all: --python-version 3.12 -d dl openpyxl et_xmlfile xlrd xlsxwriter;
unzip each wheel into one dir, drop *.dist-info, zip the dir contents.
