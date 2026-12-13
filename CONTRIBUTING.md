# Contributing to WP OpenSEO

English and Brazilian Portuguese are welcome. For a bug, include the WordPress and PHP versions, editor, active modules, steps to reproduce and expected result. Use synthetic data. [Report security issues privately](SECURITY.md).

## Local checks

Use Python 3.10+, Docker and Docker Compose v2. The suite creates disposable installations and blocks outgoing WordPress HTTP and mail. Run from the repository root.

```sh
python -c "import sys, json, subprocess as sp; sys.path.insert(0,'tests'); from e2e_sitemap54 import compose_data; sp.run(['docker','compose','-p','sxopen-images','-f','-','pull'],input=compose_data(),check=True)"
python -B -X utf8 tests/run.py
```

The first command downloads the images pinned in [the test environment](tests/e2e_sitemap54.py). Skip it if the images are already present. Use `--large` for the additional volume test.

Keep a patch focused. Add a synthetic regression test for behavior changes. Update the SHA-256 entries for changed files in [the plugin manifest](build-manifest.json) and [the tests manifest](tests-manifest.json). Register new PHP scenarios in [the runner](tests/run.py). Never commit secrets or site exports.

[Setup and Redis checks in Portuguese](docs/guia.pt-BR.md)
