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

## Repeat installation from each channel

Use `scripts/release/office_install.py` from clean sibling checkouts with Python
3.12+, PHP, Composer, npm and, for full Office, Docker and pip. Provide the
reviewed, versioned distributions described above including the metapackage,
a single ZIP for each PHP package, and source builds of any non-registry
dependencies such as Packman. Only use trusted candidates. Laravel discovery
and migrations execute their code. Use disposable package-manager accounts
and a private temporary directory. No existing Laravel directory is used.

<!-- snippet: shell -->

```bash
for channel in source-consumer customer-dist; do
    python3 scripts/release/office_install.py --archives "$dist" --channel "$channel" \
        --profile core-documents
    python3 scripts/release/office_install.py --archives "$dist" --channel "$channel" \
        --profile full-ai-office --executor axiomasoft/vaulter-ai-laravel-ai
done
```

Source mode installs the built ZIPs, npm archives and wheel, and inspects
locally staged images by digest. Customer mode uses the distributions only
as expected versions and fingerprints. It resolves packages through registries,
rejects local lock URLs and npm links, pulls the pinned images and inspects their
repository digests. A registry may omit the distribution for a Composer
metapackage, which carries requirements only. For a private registry pass
`--composer-registry` with its HTTPS index and configure package-manager
authentication outside this checkout. Keep npm scoped registry configuration
in the user configuration and pip index configuration in its config file.
Use the same executor and policy for both runs.

Each invocation prints the path to `installation.json`. It includes the
channel, source commits, package and lock hashes, doctor summary and failing
stage. Keep the adjacent doctor JSON and lock files privately. A missing
registry, candidate or image leaves the channel unverified. A source success
does not qualify customer distribution. The SQLite web-auth skeleton checks
installation only. Qualify runtime services and PostgreSQL recovery separately.
The script leaves the fresh directory for inspection and never deploys it.
