# Compare an Office installation with its distributions

Use Python 3.12+, PHP and Git on the build host. Keep five sibling checkouts at
the revisions being qualified. Check the [profile catalog](../../release/office-profiles.json)
first with `php scripts/release/check-ecosystem-manifests.php --office --json`.
For a full Office consumer, install exactly one AI executor. The public
metapackage is optional. Keep opt-in integrations out of the minimal trees.

## Public consumer

Run the following from the Vaulter checkout. The build directory must be new.
The Composer installation needs access to Packman 0.1.1 and the other declared
dependencies. A local artifact mirror can supply their ZIPs in the same directory.
Use a clean Laravel 13 application with its own database and the host's configured
guard. See the [installation contract](../reference/base-install-contract.md).

```bash
set -eu
work="$(mktemp -d)"
mkdir "$work/dist"
php scripts/release/build-artifacts.php --out="$work/dist" --version=1.0.0 --ref=HEAD
npm ci
npm run build -w @vaulter/vue
npm pack -w @vaulter/vue --pack-destination "$work/dist"
composer create-project laravel/laravel "$work/app" '^13.0' --no-install --no-scripts
(
    cd "$work/app"
    composer config repositories.office '{"type":"artifact","url":"../dist"}'
    composer require axiomasoft/vaulter:1.0.0 --no-update
    composer update --prefer-dist --no-scripts --no-dev
    composer check-platform-reqs --no-dev
    npm install --ignore-scripts ../dist/vaulter-vue-*.tgz
)
python3 scripts/release/office_artifacts.py --profile core-documents \
    --archives "$work/dist" --consumer "$work/app" > "$work/comparison.json"
```

For each selected package the tool reads the actual ZIP, npm TGZ or Python
wheel. Put one candidate per name at the top level of the distribution
directory. The Composer input is an artifact ZIP with a root `composer.json`.
The allowed preparation steps are adding the version, removing source
repositories and expanding `self.version` to that version. Inside the consumer
the tool reads Composer 2 installed metadata, the npm lock and the files under
`vendor` and `node_modules`. Build npm packages in their checkout to compare
compiled `dist` files and runtime `contracts` in both directions. The metapackage has no installed files.

## Extended profiles

* For Python install the wheel with `python3 -m pip install --no-deps --target "$work/app/site-packages" "$work/dist/"*.whl`.
  The wheel's metadata, package files and installed files must agree.
* For OCI images capture the registry manifest digest from the build and
  independently from the deployment in `dist/images.json` and
  `app/images.json`. Both files map each full image name, such as
  `ghcr.io/axiomasoft/vaulter-collaboration-hub`, to `sha256:` followed by
  64 lowercase hexadecimal digits. A tag or an absent digest fails the check.
  This offline comparison does not authenticate the evidence or start services.
* Run the comparison with the corresponding profile name. The v1 catalog admits
  exact versions, same-line `self.version` and the qualified `^1.0` range.
  Keep the lock files and the JSON report with the artifact provenance.

An error exits with status 1 and identifies the failed comparison. Inspect
`dirty` before using the five Git revisions for qualification. Rebuild from
clean checkouts for a release. Continue to run the archive checks, clean-host
migrations, doctor, client import and application tests separately. To roll back
this additional gate, leave the comparison in report-only mode and retain the
existing manifest and distribution checks.
