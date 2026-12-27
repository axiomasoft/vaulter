"""Unit tests for scripts/ci/workflow-policy.py (PLAN3 P1.2, P1.6): fixtures per policy rule, plan and gate."""

import copy
import importlib.util
import io
import json
import subprocess
import tarfile
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SPEC = importlib.util.spec_from_file_location('workflow_policy', ROOT / 'scripts' / 'ci' / 'workflow-policy.py')
policy = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(policy)
RAILS_SPEC = importlib.util.spec_from_file_location('engineering_rails', ROOT / 'scripts' / 'ci' / 'engineering-rails.py')
rails = importlib.util.module_from_spec(RAILS_SPEC)
RAILS_SPEC.loader.exec_module(rails)



class EngineeringRailsTest(unittest.TestCase):
    def test_public_lock_rejects_a_transitive_collaboration_dev_dependency(self):
        with tempfile.TemporaryDirectory() as tmp:
            lock = Path(tmp) / 'package-lock.json'
            lock.write_text(json.dumps({'packages': {
                'node_modules/tool/node_modules/yjs': {'version': '13.6.33', 'license': 'MIT', 'dev': True},
            }}))
            self.assertEqual(['yjs: private collaboration dependency'], list(rails.scan_lock(lock)))

    def test_disallowed_and_unlicensed_runtime_dependencies(self):
        self.assertTrue(list(rails.dependency_problems({'version': '3.0.0'}, '@tiptap-pro/secret', ['MIT'])))
        self.assertTrue(list(rails.dependency_problems({'version': '1.0.0'}, 'unlicensed-package', ['UNLICENSED'])))
        self.assertTrue(list(rails.dependency_problems({'version': '1.0.0'}, 'copyleft-package', ['GPL-3.0-only'])))
        self.assertFalse(list(rails.dependency_problems({'version': '1.0.0'}, 'dual-license', ['GPL-3.0-only', 'MIT'])))

    def test_composer_scans_shipped_runtime_dependencies_in_the_dev_lock_section(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / 'release').mkdir()
            (root / 'packages/optional').mkdir(parents=True)
            (root / 'release/packages.json').write_text(json.dumps({
                'php': [{'name': 'vaulter/optional', 'path': 'packages/optional'}],
            }))
            (root / 'packages/optional/composer.json').write_text(json.dumps({
                'require': {'vendor/runtime': '*'},
                'require-dev': {'vendor/tool': '*'},
            }))
            lock = root / 'composer.lock'
            lock.write_text(json.dumps({
                'packages': [
                    {'name': 'vendor/root', 'version': '1.0', 'license': ['GPL-3.0-only']},
                ],
                'packages-dev': [
                    {'name': 'vaulter/optional', 'version': '1.0', 'license': ['proprietary']},
                    {'name': 'vendor/runtime', 'version': '1.0', 'license': ['MIT'],
                     'require': {'vendor/transport': '*'}},
                    {'name': 'dunglas/mercure', 'version': '1.0', 'license': ['MIT'],
                     'provide': {'vendor/transport': '1.0'}},
                    {'name': 'vendor/tool', 'version': '1.0', 'license': ['GPL-3.0-only']},
                ],
            }))

            self.assertCountEqual([
                'vendor/root@1.0: no approved runtime license (GPL-3.0-only)',
                'dunglas/mercure@1.0: dependency forbidden',
            ], rails.scan_lock(lock))

    def test_frontend_version_floor(self):
        self.assertTrue(list(rails.dependency_problems({'version': '3.5.41'}, 'vue', ['MIT'])))
        self.assertFalse(list(rails.dependency_problems({'version': '3.5.42'}, 'vue', ['MIT'])))

    def test_new_suppressions_require_a_real_adr(self):
        diff = '\n'.join((
            '+++ b/packages/core/tests/FooTest.php', '@@ -1 +8,4 @@',
            '-// @phpstan-ignore next', '+// @phpstan-ignore reason',
            '+test()->skip(true); // ADR-9999',
            '+test()->skip(true); // ADR-0005',
            '+// @psalm-suppress Thing',
        ))
        result = list(rails.added_suppressions(diff, lambda adr: adr == '0005'))
        self.assertEqual([8, 9, 11], [int(line.split(':')[1]) for line in result])

    def test_image_rules_refuse_bundled_storage_and_linked_antivirus(self):
        source = '# minio/minio reference\nFROM minio/minio:latest\nRUN apt-get install libclamav12\nRUN apt-get install clamd'
        self.assertEqual(['2', '3'], [issue.split(':')[0] for issue in rails.image_problems(source)])

    def test_repository_ip_guard_checks_paths_and_contents_outside_runtime_lockfiles(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            subprocess.run(['git', 'init', '-q', tmp], check=True)
            retired = 'plan/' 'tiptap-pro'
            (root / retired).mkdir(parents=True)
            (root / retired / 'placeholder').touch()
            (root / '.gitignore').write_text('private.txt\n')
            (root / 'private.txt').write_text('TIPTAP_' 'TEAM_ID=local-value')
            (root / ('tiptap-pro-' 'extension.tgz')).touch()
            (root / 'dev.txt').write_text('\n'.join((
                'TIPTAP_' 'TEAM_ID=unexpected-value',
                'https://tenant.COLLAB.' 'TIPTAP.CLOUD',
                'https://registry.' 'tiptap.dev',
                f'../{retired}/notes',
                'file:vendor/tiptap-pro-' 'extension.tgz',
            )))
            subprocess.run(['git', 'add', '--', 'dev.txt', retired], cwd=root, check=True)

            self.assertCountEqual([
                'repository path: retired Tiptap Pro path',
                'repository path: commercial package tarball',
                'dev.txt:1: Tiptap team identifier',
                'dev.txt:2: Tiptap collaboration host',
                'dev.txt:3: commercial Tiptap registry',
                'dev.txt:4: retired Tiptap Pro path',
                'dev.txt:5: commercial package tarball',
            ], rails.repository_ip_problems(root))

    def test_repository_ip_guard_allows_the_scrub_command_and_public_npm_archives(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            subprocess.run(['git', 'init', '-q', tmp], check=True)
            runbook = root / 'docs/security/git-history-scrub-runbook.md'
            runbook.parent.mkdir(parents=True)
            retired = 'plan/' 'tiptap-pro'
            command = f'git filter-repo --invert-paths --path {retired} --path plan --path audits\n'
            runbook.write_text(command)
            (root / 'lock.json').write_text('https://registry.npmjs.org/@tiptap/core/-/core-3.34.0.tgz')
            for name, filename in (('@tiptap/core', 'core.tgz'), ('@tiptap-pro/extension', 'extension.tgz')):
                data = json.dumps({'name': name}).encode()
                with tarfile.open(root / filename, 'w:gz') as archive:
                    member = tarfile.TarInfo('package/package.json')
                    member.size = len(data)
                    archive.addfile(member, io.BytesIO(data))

            self.assertEqual(['extension.tgz: commercial package tarball'], list(rails.repository_ip_problems(root)))
            runbook.write_text(command + f'copied from {retired}\n')
            (root / 'copy.md').write_text(command)
            self.assertCountEqual([
                'extension.tgz: commercial package tarball',
                'docs/security/git-history-scrub-runbook.md:2: retired Tiptap Pro path',
                'copy.md:1: retired Tiptap Pro path',
            ], rails.repository_ip_problems(root))


def test_doc(**extra):
    doc = {
        'on': {'push': {}, 'pull_request': {}},
        'concurrency': {'group': 'g', 'cancel-in-progress': "${{ github.event_name == 'pull_request' }}"},
        'jobs': {'t': {'runs-on': 'ubuntu-latest', 'timeout-minutes': 30,
                       'steps': [{'uses': 'shivammathur/setup-php@v2', 'with': {'coverage': 'none'}},
                                 {'run': 'vendor/bin/pest --ci'}]}},
    }
    doc.update(extra)
    return doc


class WorkflowPolicyTest(unittest.TestCase):
    def errors(self, name, doc):
        return policy.check_workflow(name, doc)

    def test_repository_workflows_pass(self):
        self.assertEqual([], policy.check_dir(ROOT / '.github' / 'workflows'))

    def test_yaml12_loader_keeps_on_as_string(self):
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / 'w.yml'
            path.write_text('on:\n  workflow_dispatch:\njobs: {}\nflag: yes\nreal: true\n')
            doc = policy.load_workflow(path)
        self.assertIn('on', doc)
        self.assertNotIn(True, doc)
        self.assertEqual('yes', doc['flag'])
        self.assertIs(True, doc['real'])

    def test_comment_is_not_a_command(self):
        with tempfile.TemporaryDirectory() as tmp:
            Path(tmp, 'a.yml').write_text(
                "on: [push, pull_request]\nconcurrency: {group: test, cancel-in-progress: true}\n# pest --coverage\njobs:\n  j:\n    timeout-minutes: 5\n"
                "    steps:\n      - run: echo ok # --coverage\n")
            doc = policy.load_workflow(Path(tmp, 'a.yml'))
        self.assertEqual([], self.errors('a.yml', doc))

    def test_load_manual_only(self):
        doc = {'on': {'workflow_dispatch': {}, 'schedule': [{'cron': '1 1 * * *'}]},
               'jobs': {'j': {'timeout-minutes': 5, 'steps': []}}}
        self.assertTrue(any('exactly workflow_dispatch' in e for e in self.errors('load.yml', doc)))

    def test_old_pr_trap_in_job_if(self):
        doc = {'on': {'workflow_dispatch': {}},
               'jobs': {'guard': {'if': "github.event_name == 'pull_request'", 'timeout-minutes': 5, 'steps': []}}}
        self.assertTrue(any('always skipped' in e for e in self.errors('load.yml', doc)))

        doc['jobs']['guard']['if'] = "inputs.run != 'regression'"
        self.assertFalse(any('always skipped' in e for e in self.errors('load.yml', doc)))

    def test_missing_timeout(self):
        doc = test_doc()
        del doc['jobs']['t']['timeout-minutes']
        self.assertTrue(any('timeout-minutes' in e for e in self.errors('tests.yml', doc)))

    def test_pr_workflow_must_cancel(self):
        doc = test_doc()
        doc['concurrency']['cancel-in-progress'] = "${{ github.ref != 'refs/heads/main' }}"
        self.assertEqual([], self.errors('tests.yml', doc))

        del doc['concurrency']
        self.assertTrue(any('must cancel' in e for e in self.errors('tests.yml', doc)))

    def test_publishing_workflow_must_not_cancel(self):
        doc = {'on': {'push': {}}, 'concurrency': {'group': 'g', 'cancel-in-progress': True},
               'jobs': {'j': {'timeout-minutes': 5, 'steps': []}}}
        self.assertTrue(any('must not cancel' in e for e in self.errors('release-npm.yml', doc)))

        doc['concurrency']['cancel-in-progress'] = "${{ github.ref != 'refs/heads/main' }}"
        self.assertTrue(any('must not cancel' in e for e in self.errors('release-npm.yml', doc)))

        doc['concurrency']['cancel-in-progress'] = False
        self.assertEqual([], self.errors('release-npm.yml', doc))

    def test_no_coverage_on_pr(self):
        base = test_doc()
        self.assertEqual([], self.errors('tests.yml', base))

        for mutate in (
            lambda d: d['jobs']['t']['steps'][1].update(run='vendor/bin/pest --coverage --min=80'),
            lambda d: d['jobs']['t']['steps'][0]['with'].update(coverage='xdebug'),
            lambda d: d['jobs']['t']['steps'][1].update(env={'XDEBUG_MODE': 'coverage'}),
            lambda d: d['jobs']['t']['steps'].append({'uses': 'codecov/codecov-action@v7', 'with': {'files': 'c.xml'}}),
        ):
            doc = copy.deepcopy(base)
            mutate(doc)
            self.assertTrue(any('coverage' in e.lower() for e in self.errors('tests.yml', doc)), doc)


def consumer_job():
    return {'needs': 'changes', 'if': "needs.changes.outputs.has_consumer == 'true'", 'runs-on': 'ubuntu-latest',
            'timeout-minutes': 30, 'strategy': {'fail-fast': False, 'matrix': '${{ fromJSON(needs.changes.outputs.consumer_matrix) }}'},
            'steps': [{'run': 'scripts/release/consumer-check.sh "$PACKAGE"'}]}


def contract_job():
    return {'needs': 'changes', 'if': "needs.changes.outputs.has_contract_bc == 'true'", 'timeout-minutes': 15,
            'env': {**{key: '${{ vars.' + key + ' }}' for key in ('BC_HOST_BOOTSTRAP', 'BC_TOOL_ROOT', 'BC_TOOL_REV', 'BC_RUNTIME_APPROVAL', 'BC_SHA256SUMS')},
                    'BC_REQUIRED_LINES': ','.join(policy.REQUIRED_BC_LINES), 'BC_SELECTED_LINES': 'all'},
            'steps': [{'uses': 'actions/checkout@v4', 'with': {'fetch-depth': 0, 'fetch-tags': True, 'persist-credentials': False}},
                      {'run': '"$BC_HOST_PYTHON" -I "$BC_HOST_BOOTSTRAP"'}]}


def npm_job(workspace, lane):
    steps = [{'uses': 'actions/checkout@v4', 'with': {'persist-credentials': False}},
             {'run': f'npm run api:surface:check --workspace {workspace}'}]
    if workspace == '@vaulter/vue':
        steps.append({'run': 'npm run api:check --workspace @vaulter/vue'})
        steps.append({'run': 'npm run budget:check --workspace @vaulter/vue'})
    return {'needs': 'changes', 'if': f"needs.changes.outputs.has_{lane} == 'true'", 'timeout-minutes': 30,
            'permissions': {'contents': 'read'}, 'steps': steps}


def e2e_job():
    return {
        'needs': ['changes', 'vue'],
        'if': "!cancelled() && (needs.changes.outputs.has_vue == 'true' || needs.changes.outputs.has_consumer == 'true') && (needs.vue.result == 'success' || needs.vue.result == 'skipped')",
        'timeout-minutes': 30,
        'strategy': {'fail-fast': False, 'matrix': {'engine': ['sqlite', 'pgsql']}},
        'services': {'postgres': {'image': 'postgres:18.7-alpine@sha256:' + '0' * 64}},
        'steps': [{'run': 'PACKMAN_REF="909b7472e57af20eb65e85bbc7434a2c912655bb"\ntest "$(git -C ../packman rev-parse --verify "${PACKMAN_REF}^{commit}")" = "${PACKMAN_REF}"\nexport PACKMAN_REF\nbash e2e/consumers/documents-basic/run.sh'}],
    }


def ci_doc():
    lanes = [policy.lane_job(lane) for lane in policy.LANES]
    plan_env = {variable: '${{ vars.' + variable + ' }}' for variable in policy.BC_HOST_VARIABLES}
    jobs = {'changes': {'runs-on': 'ubuntu-latest', 'timeout-minutes': 10, 'steps': [{'id': 'plan', 'env': plan_env, 'run': 'true'}]}}
    for lane in lanes:
        jobs[lane] = {'needs': 'changes', 'runs-on': 'ubuntu-latest', 'timeout-minutes': 10, 'steps': []}
    jobs['sca'] = copy.deepcopy(policy.load_workflow(ROOT / '.github/workflows/ci.yml')['jobs']['sca'])
    jobs['consumer-isolation'] = consumer_job()
    jobs['contract-bc'] = contract_job()
    jobs['vue'] = npm_job('@vaulter/vue', 'vue')
    jobs['e2e-documents'] = e2e_job()
    jobs['changes']['outputs'] = {output: '${{ steps.plan.outputs.' + output + ' }}' for output in ('has_contract_bc', 'contract_bc_provisioned', 'contract_bc_required_lines', 'contract_bc_selected_lines')}
    jobs['ci-gate'] = {'name': 'CI gate', 'if': 'always()', 'needs': ['changes'] + lanes + ['e2e-documents', 'sca'],
                       'runs-on': 'ubuntu-latest', 'timeout-minutes': 5, 'steps': [{'run': 'true'}]}
    return {
        'on': {'push': {'branches': ['main']}, 'pull_request': {'branches': ['main']}, 'workflow_dispatch': {}},
        'concurrency': {'group': 'g', 'cancel-in-progress': "${{ github.event_name == 'pull_request' }}"},
        'env': {'PHP_SUPPORT': json.dumps(policy.derive_support(ROOT))},
        'jobs': jobs,
    }


def split_doc():
    return {
        'on': {'push': {'tags': ['*']}},
        'jobs': {
            'qualification': {'uses': './.github/workflows/weekly-full.yml'},
            'verify-release-sha': {'needs': 'qualification', 'timeout-minutes': 20, 'steps': [
                {'env': {'RELEASE_SHA': '${{ github.sha }}'}, 'run': "required_checks=(\n 'CI gate'\n)\ngh api checks"}]},
            'route': {'needs': 'verify-release-sha', 'timeout-minutes': 10, 'steps': [
                {'run': 'php scripts/release/route-release.php --tag="$T" --evidence-dir=release-evidence'}]},
            'split': {'needs': 'route', 'timeout-minutes': 20, 'steps': [{'env': {'T': '${{ secrets.GH_ACCESS_TOKEN }}'}}]},
        },
    }


def publisher_doc(publisher, credential):
    perms = {'contents': 'read', 'id-token': 'write'} if credential == 'id-token' else {'contents': 'read'}
    steps = [{'run': 'npm publish "${tgz}" --ignore-scripts --access "${access}" --provenance'}] if credential == 'id-token' else [{'uses': credential}]
    return {
        'on': {'push': {'tags': ['*']}},
        'jobs': {
            'route': {'timeout-minutes': 10, 'permissions': {'contents': 'read'}, 'steps': [
                {'run': 'php scripts/release/route-release.php --tag="$T" --evidence-dir=release-evidence'}]},
            publisher: {'needs': 'route', 'timeout-minutes': 20, 'permissions': perms, 'steps': steps},
        },
    }


def selector(status='ok', exit_code=0, suites=(), errors=()):
    return {'status': status, 'exit': exit_code, 'errors': list(errors),
            'runs': [{'suite': suite, 'engine': 'sqlite'} for suite in suites]}


def needs(results, **outputs):
    """toJSON(needs) of ci-gate: `results` maps job to result, `outputs` are the outputs of `changes`."""
    base = {'skip_reason': '', 'has_quality': 'false', 'has_fast': 'false', 'has_db': 'false', 'has_serial': 'false',
            'has_consumer': 'false', 'has_vue': 'false', 'has_repo': 'false', 'has_openapi': 'false', 'has_contract_bc': 'false'}
    base.update({k: v for k, v in outputs.items()})
    if not base['skip_reason'] and any(base.get('has_' + lane) == 'true' for lane in policy.LANES):
        base['has_contract_bc'] = outputs.get('has_contract_bc', 'true')
    for field in ('contract_bc_required_lines', 'contract_bc_selected_lines'):
        base.setdefault(field, json.dumps(list(policy.REQUIRED_BC_LINES)))
    out = {job: {'result': result, 'outputs': {}} for job, result in results.items()}
    out.setdefault('contract-bc', {'result': 'success' if base['has_contract_bc'] == 'true' else 'skipped', 'outputs': {}})
    out.setdefault('e2e-documents', {'result': 'success' if (base.get('has_vue') == 'true' or base.get('has_consumer') == 'true') else 'skipped', 'outputs': {}})
    out.setdefault('sca', {'result': 'success', 'outputs': {}})
    out['changes'] = {'result': results.get('changes', 'success'), 'outputs': base}
    return out


class SingleCiTest(unittest.TestCase):
    support = policy.derive_support(ROOT)

    def plan(self, changes, pgsql=None, mysql=None):
        return policy.plan_outputs(self.support, 'changed', changes, {'pgsql': pgsql or selector(), 'mysql': mysql or selector()})

    # -- policy over the workflow documents -----------------------------------------------------------------------

    def test_ci_fixture_holds_and_the_repository_ci_passes(self):
        self.assertEqual([], policy.check_ci(ci_doc(), ROOT))

    def test_ci_has_no_path_filter(self):
        for event in ('push', 'pull_request'):
            doc = ci_doc()
            doc['on'][event]['paths'] = ['packages/**']
            self.assertTrue(any('paths filter' in e for e in policy.check_ci(doc, ROOT)), event)
        doc = ci_doc()
        doc['on']['pull_request']['paths-ignore'] = ['docs/**']
        self.assertTrue(any('paths filter' in e for e in policy.check_ci(doc, ROOT)))

    def test_gate_needs_every_job_and_always_runs(self):
        doc = ci_doc()
        doc['jobs']['ci-gate']['needs'].remove('db')
        self.assertTrue(any("does not need ['db']" in e for e in policy.check_ci(doc, ROOT)))

        doc = ci_doc()
        del doc['jobs']['ci-gate']['if']
        self.assertTrue(any('always()' in e for e in policy.check_ci(doc, ROOT)))

        doc = ci_doc()
        doc['jobs']['ci-gate']['name'] = 'Gate'
        self.assertTrue(any("must be named 'CI gate'" in e for e in policy.check_ci(doc, ROOT)))

        doc = ci_doc()
        doc['jobs']['extra'] = {'needs': 'changes', 'runs-on': 'x', 'timeout-minutes': 5, 'steps': []}
        self.assertTrue(any("does not need ['extra']" in e for e in policy.check_ci(doc, ROOT)))

    def test_every_lane_depends_on_changes(self):
        doc = ci_doc()
        del doc['jobs']['fast']['needs']
        self.assertTrue(any('fast does not need `changes`' in e for e in policy.check_ci(doc, ROOT)))

    def test_support_matrix_follows_composer(self):
        support = self.support
        self.assertEqual(['13'], support['core']['lines'])
        self.assertEqual(['13'], support['filament']['lines'], 'filament requires Testbench ^11 only')
        self.assertEqual(['13'], support['azguard']['lines'])
        self.assertTrue(support['azguard']['azguard'])
        self.assertFalse(support['azguard']['serial'])
        self.assertTrue(support['drive']['serial'])

        doc = ci_doc()
        declared = json.loads(doc['env']['PHP_SUPPORT'])
        declared['filament']['lines'] = ['12', '13']
        doc['env']['PHP_SUPPORT'] = json.dumps(declared)
        self.assertTrue(any('PHP_SUPPORT[filament]' in e for e in policy.check_ci(doc, ROOT)))

        doc = ci_doc()
        del doc['env']
        self.assertTrue(any('PHP_SUPPORT' in e for e in policy.check_ci(doc, ROOT)))

    def test_removed_workflows_are_reported(self):
        with tempfile.TemporaryDirectory() as tmp:
            workflows = Path(tmp, '.github', 'workflows')
            workflows.mkdir(parents=True)
            for name in ('tests.yml', 'frontend.yml'):
                (workflows / name).write_text('on: [push]\njobs: {}\n')
            errors = policy.check_dir(workflows)
        self.assertTrue(any(e.startswith('tests.yml: a per-package') for e in errors))
        self.assertTrue(any(e.startswith('frontend.yml: a per-package') for e in errors))

    def test_weekly_triggers_and_contents(self):
        doc = policy.load_workflow(ROOT / '.github' / 'workflows' / 'weekly-full.yml')
        self.assertEqual([], policy.check_weekly(doc, ROOT))

        self.assertNotIn('schedule', doc['on'])
        broken = copy.deepcopy(doc)
        broken['on']['schedule'] = [{'cron': '0 4 * * 1'}]
        self.assertTrue(any('no schedule' in e for e in policy.check_weekly(broken, ROOT)))

        broken = copy.deepcopy(doc)
        del broken['on']['workflow_call']
        self.assertTrue(any('triggers must be exactly' in e for e in policy.check_weekly(broken, ROOT)))

        broken = copy.deepcopy(doc)
        broken['jobs']['stand']['steps'] = []
        self.assertTrue(any('scripts/t stand' in e for e in policy.check_weekly(broken, ROOT)))

        broken = copy.deepcopy(doc)
        broken['jobs']['full-gate']['needs'].remove('stand')
        self.assertTrue(any("does not need ['stand']" in e for e in policy.check_weekly(broken, ROOT)))

    def test_php_matrix_expansion_and_weekly_86_advisory(self):
        out = policy.plan_outputs(self.support, 'all', php_versions=('8.4', '8.5'))
        fast = json.loads(out['fast_matrix'])['include']
        self.assertEqual(16, len(fast))
        self.assertEqual({'8.4', '8.5'}, {row['php'] for row in fast})

        ci = policy.load_workflow(ROOT / '.github' / 'workflows' / 'ci.yml')
        self.assertIn('--php 8.5,8.6 --php-wide fast', ci['jobs']['changes']['steps'][-1]['run'])
        self.assertEqual(['8.5', '8.6'], ci['jobs']['repo']['strategy']['matrix']['php'])

        weekly = policy.load_workflow(ROOT / '.github' / 'workflows' / 'weekly-full.yml')
        self.assertIn('--php 8.5,8.6', weekly['jobs']['plan']['steps'][-1]['run'])
        self.assertEqual("${{ matrix.php == '8.6' }}", weekly['jobs']['full']['continue-on-error'])
        self.assertEqual(['8.5', '8.6'], weekly['jobs']['repo']['strategy']['matrix']['php'])

    def test_pr_plan_crosses_php_only_on_the_fast_lane(self):
        wide = policy.plan_outputs(self.support, 'all', php_versions=('8.4', '8.5'))
        thin = policy.plan_outputs(self.support, 'all', php_versions=('8.4', '8.5'), php_wide=frozenset({'fast'}))
        rows = lambda out, lane: json.loads(out[f'{lane}_matrix'])['include']
        self.assertEqual(rows(wide, 'fast'), rows(thin, 'fast'))
        for lane in ('quality', 'db', 'serial', 'consumer'):
            self.assertEqual({'8.4'}, {row['php'] for row in rows(thin, lane)}, lane)
            self.assertEqual(len(rows(wide, lane)), 2 * len(rows(thin, lane)), lane)
            # one row per check name: the thinned lanes no longer repeat a name that omits the PHP version
            self.assertEqual(len(rows(thin, lane)), len({json.dumps({k: v for k, v in r.items() if k != 'php'}, sort_keys=True) for r in rows(thin, lane)}))

    def test_ci_push_runs_on_main_only(self):
        doc = policy.load_workflow(ROOT / '.github' / 'workflows' / 'ci.yml')
        self.assertEqual(['main'], doc['on']['push']['branches'])
        self.assertFalse(any('push must be limited' in e for e in policy.check_ci(doc, ROOT)))
        broken = copy.deepcopy(doc)
        broken['on']['push']['branches'] = ['main', 'feat/**']
        self.assertTrue(any('push must be limited' in e for e in policy.check_ci(broken, ROOT)))

    # -- the release handshake ------------------------------------------------------------------------------------

    def test_release_handshake(self):
        self.assertEqual([], policy.check_split(split_doc()))

        doc = split_doc()
        doc['jobs']['verify-release-sha']['needs'] = []
        self.assertTrue(any('must need qualification' in e for e in policy.check_split(doc)))

        doc = split_doc()
        del doc['jobs']['qualification']
        self.assertTrue(any('exactly one job must call' in e for e in policy.check_split(doc)))

        doc = split_doc()
        doc['jobs']['verify-release-sha']['steps'][0]['env'] = {'RELEASE_SHA': 'HEAD'}
        self.assertTrue(any('exact tagged SHA' in e for e in policy.check_split(doc)))

        doc = split_doc()
        doc['jobs']['verify-release-sha']['steps'][0]['run'] += '\nuntil gh run list; do sleep 30; done'
        self.assertTrue(any('must not poll' in e for e in policy.check_split(doc)))

        doc = split_doc()
        doc['jobs']['verify-release-sha']['steps'][0]['run'] = "required_checks=('Laravel Pint')"
        errors = policy.check_split(doc)
        self.assertTrue(any("'CI gate'" in e for e in errors))
        self.assertTrue(any('pre-P1.6' in e for e in errors))

        doc = split_doc()
        doc['jobs']['split']['needs'] = 'verify-release-sha'
        self.assertTrue(any('split must need route' in e for e in policy.check_split(doc)))

        doc = split_doc()
        doc['jobs']['route']['needs'] = 'qualification'
        self.assertTrue(any('route must need verify-release-sha' in e for e in policy.check_split(doc)))

        doc = split_doc()
        doc['jobs']['route']['steps'] = [{'run': 'echo ok'}]
        self.assertTrue(any('must run scripts/release/route-release.php' in e for e in policy.check_split(doc)))

        doc = split_doc()
        doc['jobs']['route']['steps'][0]['env'] = {'T': '${{ secrets.GH_ACCESS_TOKEN }}'}
        self.assertTrue(any('must not hold the publisher credential GH_ACCESS_TOKEN' in e for e in policy.check_split(doc)))

    def test_npm_publisher_route_before_any_credential(self):
        for name, (publisher, credentials) in policy.PUBLISHERS.items():
            doc = publisher_doc(publisher, credentials[0])
            self.assertEqual([], policy.check_publisher(name, doc), name)

            missing = publisher_doc(publisher, credentials[0])
            missing['jobs'][publisher]['needs'] = []
            self.assertTrue(any('must need route' in e for e in policy.check_publisher(name, missing)), name)

            leaking = publisher_doc(publisher, credentials[0])
            leaking['jobs']['route']['permissions'] = {'contents': 'read', 'id-token': 'write'}
            self.assertTrue(any('must not mint an OIDC id-token' in e for e in policy.check_publisher(name, leaking)), name)

            legacy_token = publisher_doc(publisher, credentials[0])
            legacy_token['jobs'][publisher]['env'] = {'NODE_AUTH_TOKEN': '${{ secrets.NPM_TOKEN }}'}
            self.assertTrue(any('OIDC Trusted Publishing' in e for e in policy.check_publisher(name, legacy_token)), name)

            bare = publisher_doc(publisher, credentials[0])
            bare['jobs']['route']['steps'] = [{'run': 'echo ok'}]
            self.assertTrue(any('route-release.php' in e for e in policy.check_publisher(name, bare)), name)

    def test_repository_publishers_hold_credentials_only_after_route(self):
        workflows = ROOT / '.github' / 'workflows'
        for name in policy.PUBLISHERS:
            self.assertEqual([], policy.check_publisher(name, policy.load_workflow(workflows / name)), name)

    # -- plan: selector JSON -> job outputs -----------------------------------------------------------------------

    def test_docs_only_is_an_explicit_skip(self):
        out = self.plan(selector('docs_only', 0))
        self.assertEqual('docs-only', out['skip_reason'])
        for lane in policy.LANES:
            self.assertEqual('false', out[f'has_{lane}'])
        self.assertEqual({'include': []}, json.loads(out['fast_matrix']))
        self.assertEqual('docs-only', self.plan(selector('no_changes', 0))['skip_reason'])

    def test_stand_only_is_an_explicit_skip(self):
        self.assertEqual('stand-only', self.plan(selector('ok', 0, ['load']))['skip_reason'])

    def test_changed_drive_plans_the_laravel_13_line_and_serial(self):
        out = self.plan(selector('ok', 0, ['drive', 'documents', 'filament']),
                        pgsql=selector('ok', 0, ['drive']), mysql=selector('ok', 0, ['drive']))
        fast = json.loads(out['fast_matrix'])['include']
        self.assertEqual({('drive', '13.*', '^11.0'), ('documents', '13.*', '^11.0'), ('filament', '13.*', '^11.0')},
                         {(r['package'], r['laravel'], r['testbench']) for r in fast})
        self.assertEqual([('drive', 'pgsql', '18.7', '5432', 'vaulter'), ('drive', 'pgsql', '19.0', '5432', 'vaulter'),
                          ('drive', 'mysql', '9.7', '3306', 'root')],
                         [(r['package'], r['engine'], r['version'], r['port'], r['username']) for r in json.loads(out['db_matrix'])['include']])
        self.assertEqual(['drive', 'documents'] * 2, [r['package'] for r in json.loads(out['serial_matrix'])['include']],
                         'serial runs the affected suites that have serial cases; filament has none')
        self.assertEqual('', out['skip_reason'])
        self.assertEqual('true', out['has_quality'])
        self.assertEqual('false', out['has_vue'])
        self.assertEqual('true', out['has_openapi'])

    def test_exit_2_plan_is_the_full_affected_set(self):
        suites = ['core', 'integration', 'media', 'drive', 'documents', 'webhooks', 'azguard', 'filament', 'load', 'repo', 'vue']
        out = self.plan(selector('unknown', 2, suites))
        self.assertEqual('true', out['has_vue'])
        self.assertEqual('true', out['has_repo'])
        self.assertEqual(8, len(json.loads(out['fast_matrix'])['include']))  # one Laravel 13 line for each package
        self.assertEqual(8, len(json.loads(out['quality_matrix'])['include']))
        self.assertEqual(['core', 'media', 'drive', 'documents', 'webhooks'],
                         [r['package'] for r in json.loads(out['consumer_matrix'])['include']])

    def test_harness_change_still_runs_the_repository_wide_pint(self):
        out = self.plan(selector('ok', 0, ['repo']))
        self.assertEqual(['core'], [r['package'] for r in json.loads(out['quality_matrix'])['include']])
        self.assertEqual('true', out['has_repo'])
        self.assertEqual('false', out['has_fast'])

    def test_unusable_selector_plan_is_an_error_not_a_skip(self):
        for bad in (selector('invalid_map', 2), selector('error', 2), selector('ok', 3), selector('ok', 0, ['core'], ['boom'])):
            with self.assertRaises(ValueError):
                self.plan(bad)
        with self.assertRaises(ValueError):
            self.plan(selector('ok', 0, ['core']), pgsql=selector('error', 2))

    def test_no_base_plans_everything(self):
        out = policy.plan_outputs(self.support, 'all')
        self.assertEqual('', out['skip_reason'])
        self.assertEqual('true', out['has_fast'])
        db = json.loads(out['db_matrix'])['include']
        # Every package with database tests on the configured engines; filament has none, so no db lane.
        self.assertEqual(21, len(db))
        self.assertNotIn('filament', {row['package'] for row in db})
        self.assertEqual(12, len(json.loads(out['serial_matrix'])['include']))
        self.assertEqual(5, len(json.loads(out['consumer_matrix'])['include']))
        with self.assertRaises(ValueError):
            policy.plan_outputs(self.support, 'changed')

    # -- webhooks and the consumer lane ---------------------------------------------------------------

    def test_integration_is_a_root_suite_of_every_test_lane(self):
        support = policy.derive_support(ROOT)
        self.assertEqual('.', support['integration']['dir'])
        self.assertEqual(['13'], support['integration']['lines'])
        self.assertTrue(support['integration']['serial'])
        out = self.plan(selector('ok', 0, ['integration']), pgsql=selector('ok', 0, ['integration']), mysql=selector('ok', 0, ['integration']))
        self.assertEqual({('integration', '13.*')},
                         {(r['package'], r['laravel']) for r in json.loads(out['fast_matrix'])['include']})
        self.assertEqual(['integration'] * 2, [r['package'] for r in json.loads(out['serial_matrix'])['include']])
        self.assertEqual([('integration', 'pgsql'), ('integration', 'pgsql'), ('integration', 'mysql')],
                         [(r['package'], r['engine']) for r in json.loads(out['db_matrix'])['include']])
        for workflow in ('ci.yml', 'weekly-full.yml'):
            doc = policy.load_workflow(ROOT / '.github' / 'workflows' / workflow)
            declared = json.loads(doc['env']['PHP_SUPPORT'])
            del declared['integration']
            doc['env']['PHP_SUPPORT'] = json.dumps(declared)
            self.assertTrue(any('PHP_SUPPORT[integration]' in error for error in policy.check_support(workflow, doc, ROOT)))
        matrix = (ROOT / 'scripts' / 't-matrix').read_text()
        for package in ('integration', 'webhooks'):
            self.assertIn(package, matrix.split('packages=', 1)[1].splitlines()[0].split(','))

    def test_webhooks_is_a_php_package_of_every_lane(self):
        support = self.support
        self.assertIn('webhooks', policy.PHP_PACKAGES)
        self.assertEqual(['13'], support['webhooks']['lines'])
        self.assertTrue(support['webhooks']['serial'], 'its groups.php declares serial cases (forked races)')
        self.assertFalse(support['webhooks']['azguard'])

        out = self.plan(selector('ok', 0, ['webhooks']), pgsql=selector('ok', 0, ['webhooks']), mysql=selector('ok', 0, ['webhooks']))
        self.assertEqual({('webhooks', '13.*')},
                         {(r['package'], r['laravel']) for r in json.loads(out['fast_matrix'])['include']})
        self.assertEqual(['webhooks'] * 2, [r['package'] for r in json.loads(out['serial_matrix'])['include']])
        self.assertEqual([('webhooks', 'pgsql'), ('webhooks', 'pgsql'), ('webhooks', 'mysql')],
                         [(r['package'], r['engine']) for r in json.loads(out['db_matrix'])['include']])

    def test_consumer_lane_follows_the_changed_consumer_packages(self):
        out = self.plan(selector('ok', 0, ['drive', 'documents', 'filament', 'azguard']))
        self.assertEqual('true', out['has_consumer'])
        self.assertEqual(['drive', 'documents'], [r['package'] for r in json.loads(out['consumer_matrix'])['include']],
                         'filament and azguard are not consumer packages (external gate D20 / own composer check)')

        out = self.plan(selector('ok', 0, ['azguard', 'filament']))
        self.assertEqual('false', out['has_consumer'])
        self.assertEqual({'include': []}, json.loads(out['consumer_matrix']))

    def test_harness_or_manifest_change_rechecks_every_consumer(self):
        # scripts/release/*, tests/ or the manifest (an unknown path plans the whole set)
        out = self.plan(selector('ok', 0, ['repo']))
        self.assertEqual(['core', 'media', 'drive', 'documents', 'webhooks'],
                         [r['package'] for r in json.loads(out['consumer_matrix'])['include']])
        self.assertEqual('true', out['has_consumer'])

    def test_docs_only_runs_no_consumer(self):
        out = self.plan(selector('docs_only', 0))
        self.assertEqual('false', out['has_consumer'])
        self.assertEqual({'include': []}, json.loads(out['consumer_matrix']))

    def test_repository_ci_has_a_blocking_consumer_isolation_job(self):
        doc = policy.load_workflow(ROOT / '.github' / 'workflows' / 'ci.yml')
        job = doc['jobs']['consumer-isolation']
        self.assertEqual([], policy.check_consumer_isolation('ci.yml', job))
        self.assertIn('consumer-isolation', doc['jobs']['ci-gate']['needs'])
        self.assertIn('has_consumer', doc['jobs']['changes']['outputs'])
        self.assertIn('consumer_matrix', doc['jobs']['changes']['outputs'])

    def test_consumer_isolation_policy_rejects_a_soft_or_dry_lane(self):
        self.assertEqual([], policy.check_consumer_isolation('ci.yml', consumer_job()))

        soft = consumer_job()
        soft['continue-on-error'] = True
        self.assertTrue(any('blocking' in e for e in policy.check_consumer_isolation('ci.yml', soft)))

        soft = consumer_job()
        soft['steps'][0]['continue-on-error'] = True
        self.assertTrue(any('blocking' in e for e in policy.check_consumer_isolation('ci.yml', soft)))

        dry = consumer_job()
        dry['steps'][0]['run'] += ' --dry-run'
        self.assertTrue(any('--dry-run' in e for e in policy.check_consumer_isolation('ci.yml', dry)))

        fixed = consumer_job()
        fixed['strategy']['matrix'] = {'package': ['core']}
        self.assertTrue(any('consumer_matrix' in e for e in policy.check_consumer_isolation('ci.yml', fixed)))

        other = consumer_job()
        other['steps'] = [{'run': 'composer test'}]
        self.assertTrue(any('consumer-check.sh' in e for e in policy.check_consumer_isolation('ci.yml', other)))

        ungated = consumer_job()
        del ungated['if']
        self.assertTrue(any('has_consumer' in e for e in policy.check_consumer_isolation('ci.yml', ungated)))

    def test_ci_requires_the_consumer_job_and_the_gate_to_need_it(self):
        doc = ci_doc()
        del doc['jobs']['consumer-isolation']
        self.assertTrue(any('no consumer-isolation job' in e for e in policy.check_ci(doc, ROOT)))

        doc = ci_doc()
        doc['jobs']['ci-gate']['needs'].remove('consumer-isolation')
        self.assertTrue(any("does not need ['consumer-isolation']" in e for e in policy.check_ci(doc, ROOT)))

    def test_gate_is_red_when_an_expected_consumer_lane_did_not_succeed(self):
        for result in ('failure', 'cancelled', 'skipped'):
            red = needs({'quality': 'skipped', 'fast': 'skipped', 'db': 'skipped', 'serial': 'skipped', 'consumer-isolation': result,
                         'vue': 'skipped', 'repo': 'skipped', 'openapi': 'success'},
                        has_consumer='true', has_openapi='true', consumer_matrix=self.matrix(2))
            self.assertEqual([f'consumer: required lane is {result}'], policy.gate_errors(red), result)

        empty = needs({'quality': 'skipped', 'fast': 'skipped', 'db': 'skipped', 'serial': 'skipped', 'consumer-isolation': 'skipped',
                       'vue': 'skipped', 'repo': 'skipped', 'openapi': 'success'},
                      has_consumer='true', has_openapi='true', consumer_matrix=self.matrix(0))
        self.assertIn('consumer: required lane has an empty matrix', policy.gate_errors(empty))

    def test_public_workflows_do_not_schedule_retired_addons(self):
        for name in ('ci.yml', 'weekly-full.yml'):
            doc = policy.load_workflow(ROOT / '.github' / 'workflows' / name)
            self.assertTrue({'vue', 'repo'} <= set(doc['jobs']))
            self.assertTrue({'vue-collaboration', 'hub'}.isdisjoint(doc['jobs']))
        self.assertNotIn('collaboration', self.support)

    # -- the release manifest and the split matrix carry webhooks -----------------------------------------------------

    def test_release_manifest_and_split_matrix_list_webhooks_once(self):
        manifest = json.loads((ROOT / 'release' / 'packages.json').read_text(encoding='utf-8'))
        entries = [p for p in manifest['php'] if p['path'] == 'packages/webhooks']
        self.assertEqual(1, len(entries))
        self.assertEqual('axiomasoft/vaulter-webhooks', entries[0]['name'])
        self.assertEqual(entries[0]['name'], entries[0]['split'])
        self.assertFalse(entries[0].get('metapackage', False))
        self.assertFalse(entries[0].get('excluded_unless_tagged', False))

        split = policy.load_workflow(ROOT / '.github' / 'workflows' / 'monorepo-split.yml')
        # the matrix is computed from the manifest by route-release.php; webhooks is a public php entry of the v1 line
        self.assertEqual('${{ fromJSON(needs.route.outputs.matrix) }}', split['jobs']['split']['strategy']['matrix']['package'])
        self.assertEqual(['v'], [e['tag_prefix'] for e in json.loads((ROOT / 'release' / 'packages.json').read_text(encoding='utf-8'))['php'] if e['name'] == 'axiomasoft/vaulter-webhooks'])
        self.assertIn('packages/webhooks', [p['path'] for p in manifest['php']])

    def test_consumer_packages_are_releasable_php_packages(self):
        manifest = json.loads((ROOT / 'release' / 'packages.json').read_text(encoding='utf-8'))
        paths = {Path(p['path']).name for p in manifest['php'] if not p.get('metapackage')}
        self.assertEqual(set(), set(policy.CONSUMER_PACKAGES) - paths)
        self.assertEqual(set(), set(policy.CONSUMER_PACKAGES) - set(policy.PHP_PACKAGES))

    # -- gate: fake changes + needs fixtures ----------------------------------------------------------------------

    def matrix(self, rows):
        return json.dumps({'include': [{'package': 'core'}] * rows})

    def test_gate_green_when_every_expected_lane_succeeded(self):
        green = needs({'quality': 'success', 'fast': 'success', 'db': 'skipped', 'serial': 'skipped', 'consumer-isolation': 'skipped', 'vue': 'skipped',
                       'repo': 'skipped', 'openapi': 'success'},
                      has_quality='true', has_fast='true', has_openapi='true',
                      quality_matrix=self.matrix(1), fast_matrix=self.matrix(2))
        self.assertEqual([], policy.gate_errors(green))

    def test_gate_red_on_failure_cancel_and_unexpected_skip(self):
        for result in ('failure', 'cancelled', 'skipped'):
            red = needs({'quality': result, 'fast': 'success', 'db': 'skipped', 'serial': 'skipped', 'consumer-isolation': 'skipped', 'vue': 'skipped',
                         'repo': 'skipped', 'openapi': 'success'},
                        has_quality='true', has_fast='true', has_openapi='true',
                        quality_matrix=self.matrix(1), fast_matrix=self.matrix(2))
            self.assertEqual([f'quality: required lane is {result}'], policy.gate_errors(red), result)

    def test_gate_red_when_an_unexpected_lane_failed_or_changes_failed(self):
        red = needs({'quality': 'success', 'fast': 'skipped', 'db': 'failure', 'serial': 'skipped', 'consumer-isolation': 'skipped', 'vue': 'skipped',
                     'repo': 'skipped', 'openapi': 'success'},
                    has_quality='true', has_openapi='true', quality_matrix=self.matrix(1))
        self.assertEqual(['db: failure'], policy.gate_errors(red))
        self.assertTrue(policy.gate_errors(needs({'changes': 'failure'})))
        self.assertTrue(policy.gate_errors(needs({'changes': 'cancelled'})))

    def test_gate_red_on_an_empty_required_matrix(self):
        red = needs({'quality': 'success', 'fast': 'skipped', 'db': 'skipped', 'serial': 'skipped', 'consumer-isolation': 'skipped', 'vue': 'skipped',
                     'repo': 'skipped', 'openapi': 'success'},
                    has_quality='true', has_fast='true', has_openapi='true', quality_matrix=self.matrix(1), fast_matrix=self.matrix(0))
        errors = policy.gate_errors(red)
        self.assertIn('fast: required lane has an empty matrix', errors)
        self.assertIn('fast: required lane is skipped', errors)

    def test_gate_accepts_only_an_explicit_skip_when_nothing_ran(self):
        skipped = {policy.lane_job(lane): 'skipped' for lane in policy.LANES}
        self.assertEqual([], policy.gate_errors(needs(skipped, skip_reason='docs-only')))
        self.assertEqual(['changes: no lane expected and no explicit skip reason (an empty plan is not a pass)'],
                         policy.gate_errors(needs(skipped)))
        self.assertTrue(any('yet lanes are expected' in e for e in
                            policy.gate_errors(needs(skipped, skip_reason='docs-only', has_vue='true'))))

    def test_plan_then_gate_round_trip_for_docs_only(self):
        out = self.plan(selector('docs_only', 0))
        skipped = {policy.lane_job(lane): 'skipped' for lane in policy.LANES}
        self.assertEqual([], policy.gate_errors(needs(skipped, **out)))


class ContractBoundaryTest(unittest.TestCase):
    def test_review_npm_ci_job_requires_a_blocking_declaration_guard(self):
        actual = policy.load_workflow(ROOT / '.github/workflows/ci.yml')
        for job_id, workspace in (('vue', '@vaulter/vue'),):
            command = f'npm run api:surface:check --workspace {workspace}'
            configured = copy.deepcopy(actual)
            configured['jobs'][job_id]['steps'].append({'run': command})
            for broken_step in (None, {'run': command, 'if': 'false'}, {'run': command, 'continue-on-error': True},
                                {'run': command + ' --if-present'}, {'run': command + ' || true'}):
                broken = copy.deepcopy(configured)
                broken['jobs'][job_id]['steps'] = [step for step in broken['jobs'][job_id]['steps'] if step.get('run') != command]
                if broken_step is not None:
                    broken['jobs'][job_id]['steps'].append(broken_step)
                errors = policy.check_ci(broken, ROOT)
                self.assertTrue(any(job_id + ': declaration guard' in e for e in errors), (job_id, broken_step, errors))

    def test_review_npm_php_only_line_selection_cannot_succeed_at_the_real_gate(self):
        planned = policy.plan_outputs(policy.derive_support(ROOT), 'all')
        green_jobs = {policy.lane_job(lane): 'success' for lane in policy.LANES}
        for field in ('contract_bc_required_lines', 'contract_bc_selected_lines'):
            outputs = copy.deepcopy(planned)
            outputs[field] = json.dumps(['php-public'])
            errors = policy.gate_errors(needs(green_jobs, **outputs))
            self.assertTrue(any(field in e for e in errors), (field, errors))

        for field in ('contract_bc_required_lines', 'contract_bc_selected_lines'):
            for missing in (None, 'not-json', '[]', json.dumps(['php-public'] * 4), '[{}, {}, {}, {}]'):
                outputs = dict(planned, **{field: missing})
                self.assertTrue(any(field in e for e in policy.gate_errors(needs(green_jobs, **outputs))))
        bypass = dict(planned, has_contract_bc='false')
        self.assertTrue(any('required contract gate' in e for e in policy.gate_errors(needs(green_jobs, **bypass))))
        self.assertEqual([], policy.gate_errors(needs(green_jobs, **planned)))

    def test_review_npm_trusted_policy_has_two_independent_release_lines(self):
        policy_doc = json.loads((ROOT / 'scripts/release/Contract/bc-trust-policy.json').read_text())
        self.assertEqual({'php-public', 'npm-vue'}, set(policy_doc['lines']))
        manifest = json.loads((ROOT / 'release/packages.json').read_text())
        for entry in manifest['npm']:
            version = json.loads((ROOT / entry['path'] / 'package.json').read_text())['version']
            self.assertEqual({'prefix': entry['tag_prefix'], 'major': int(version.split('.')[0])}, policy_doc['lines'][entry['release_line']])

    def test_review_npm_real_workflow_preserves_guards_conditions_and_gate_dependencies(self):
        actual = policy.load_workflow(ROOT / '.github/workflows/ci.yml')
        self.assertEqual([], policy.check_ci(actual, ROOT))
        for job_id in ('vue', 'contract-bc'):
            broken = copy.deepcopy(actual)
            broken['jobs']['ci-gate']['needs'].remove(job_id)
            self.assertTrue(any('does not need' in e for e in policy.check_ci(broken, ROOT)))
            broken = copy.deepcopy(actual)
            broken['jobs'][job_id]['if'] = 'false'
            self.assertTrue(policy.check_ci(broken, ROOT))
            broken = copy.deepcopy(actual)
            broken['jobs'][job_id]['continue-on-error'] = True
            self.assertTrue(policy.check_ci(broken, ROOT))
        for field in ('BC_REQUIRED_LINES', 'BC_SELECTED_LINES'):
            broken = copy.deepcopy(actual)
            broken['jobs']['contract-bc']['env'][field] = 'php-public'
            self.assertTrue(any(field in e for e in policy.check_ci(broken, ROOT)))
        for output in ('has_contract_bc', 'contract_bc_required_lines', 'contract_bc_selected_lines'):
            broken = copy.deepcopy(actual)
            del broken['jobs']['changes']['outputs'][output]
            self.assertTrue(any(output in e for e in policy.check_ci(broken, ROOT)))
        for job_id in ('vue',):
            for mutate in (lambda j: j.update(permissions={'contents': 'write'}),
                           lambda j: j.update(env={'TOKEN': '${{ secrets.NPM_TOKEN }}'}),
                           lambda j: j['steps'][0]['with'].update({'persist-credentials': True})):
                broken = copy.deepcopy(actual)
                mutate(broken['jobs'][job_id])
                self.assertTrue(policy.check_ci(broken, ROOT))

    def test_review_npm_trusted_host_requires_selected_lines_and_preserves_aggregate_failure(self):
        import contextlib
        import io
        import os
        import subprocess
        from unittest.mock import patch
        spec = importlib.util.spec_from_file_location('trusted_host_lines', ROOT / 'scripts/release/Contract/trusted-host.py')
        host = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(host)
        policy_doc = json.loads((ROOT / 'scripts/release/Contract/bc-trust-policy.json').read_text())
        self.assertEqual(tuple(policy.REQUIRED_BC_LINES), host.selected_lines(policy_doc))
        for field in ('required', 'selected'):
            for value in ('php-public', '', 'php-public,php-public,php-public,php-public'):
                with self.assertRaises(ValueError):
                    host.selected_lines(policy_doc, **{field: value})
        for line in ('npm-vue',):
            broken = copy.deepcopy(policy_doc)
            del broken['lines'][line]
            with self.assertRaises(ValueError): host.selected_lines(broken)
        report = {'exit': 0, 'lines': {line: {'admission': 'compared', 'base': 'release-base'} for line in policy.REQUIRED_BC_LINES}, 'changes': []}
        host.validate_line_report(report, policy.REQUIRED_BC_LINES, 0)
        for name in policy.REQUIRED_BC_LINES:
            broken = copy.deepcopy(report)
            del broken['lines'][name]
            with self.assertRaises(ValueError): host.validate_line_report(broken, policy.REQUIRED_BC_LINES, 0)
            for edit in ({'admission': 'not_checked'}, {'admission': 'initial_bootstrap'}, {'selected': False}, {'required': False}, {'status': 'pending'}):
                broken = copy.deepcopy(report)
                broken['lines'][name].update(edit)
                with self.assertRaises(ValueError): host.validate_line_report(broken, policy.REQUIRED_BC_LINES, 0)
        with self.assertRaises(ValueError): host.validate_line_report(report, policy.REQUIRED_BC_LINES, 1)
        # Stubbed coordinator/OpenAPI processes prove line/exit plumbing only; no runtime or compatibility pass.
        with tempfile.TemporaryDirectory() as tmp:
            tool = Path(tmp) / 'T'
            (tool / 'scripts/release/Contract').mkdir(parents=True)
            (tool / 'scripts/release/Contract/bc-trust-policy.json').write_text(json.dumps(policy_doc))
            env = {'BC_TOOL_ROOT': str(tool), 'BC_TOOL_REV': 'a' * 40, 'BC_SHA256SUMS': 'external', 'BC_RUNTIME_APPROVAL': 'external', 'BC_RUNTIME_APPROVAL_SHA256': 'external', 'BC_SOURCE_ROOT': '/candidate-data-only', 'BC_SOURCE_SHA': 'c' * 40}
            for coordinator_exit, openapi_exit, expected in ((0, 0, 0), (1, 0, 1), (0, 1, 1), (1, 2, 2), (0, 125, 2)):
                stub_report = dict(report, exit=coordinator_exit)
                processes = [subprocess.CompletedProcess([], coordinator_exit, json.dumps(stub_report).encode()), subprocess.CompletedProcess([], openapi_exit)]
                output = io.StringIO()
                with patch.dict(os.environ, env, clear=True), patch.object(host, 'verify', return_value=('/approved/php8.4', {'PATH': '/usr/bin:/bin'})), patch.object(host.subprocess, 'check_output', return_value='b' * 40), patch.object(host.subprocess, 'run', side_effect=processes) as run, contextlib.redirect_stdout(output):
                    self.assertEqual(expected, host.main())
                    self.assertEqual('/approved/php8.4', run.call_args_list[0].args[0][0])
                    self.assertEqual(str(tool) + '/scripts/release/bc-check.php', run.call_args_list[0].args[0][1])
                observed = json.loads(output.getvalue())
                self.assertEqual(list(policy.REQUIRED_BC_LINES), observed['required_release_lines'])
                self.assertEqual(list(policy.REQUIRED_BC_LINES), observed['selected_release_lines'])

    def test_contract_lane_is_selected_and_blocks_every_non_success(self):
        support = policy.derive_support(ROOT)
        out = policy.plan_outputs(support, 'all')
        self.assertEqual('true', out['has_contract_bc'])
        for result in ('failure', 'cancelled', 'skipped', 'missing'):
            errors = policy.gate_errors(needs({'contract-bc': result}, has_contract_bc='true'))
            self.assertTrue(any('contract_bc: required lane' in e for e in errors))
        for key in ('fetch-depth', 'fetch-tags', 'persist-credentials'):
            job = contract_job()
            del job['steps'][0]['with'][key]
            self.assertTrue(policy.check_contract_bc(job))
        job = contract_job()
        job['steps'][-1]['continue-on-error'] = True
        self.assertTrue(policy.check_contract_bc(job))
        self.assertEqual([], policy.check_contract_bc(contract_job()))

    def test_contract_lane_is_not_planned_without_a_provisioned_bc_host(self):
        support = policy.derive_support(ROOT)
        self.assertFalse(policy.bc_host_provisioned({}))
        self.assertFalse(policy.bc_host_provisioned({'BC_HOST_BOOTSTRAP': ' ', 'BC_HOST_PYTHON': ''}))
        # A partial setup counts: the job runs and fails on what is missing.
        self.assertTrue(policy.bc_host_provisioned({'BC_HOST_PYTHON': '/opt/bc/python'}))

        out = policy.plan_outputs(support, 'all', bc_provisioned=False)
        self.assertEqual('false', out['has_contract_bc'])
        self.assertEqual('false', out['contract_bc_provisioned'])
        self.assertEqual('[]', out['contract_bc_selected_lines'])
        green = {policy.lane_job(lane): 'success' for lane in policy.LANES if lane != 'contract_bc'}
        self.assertEqual([], policy.gate_errors(needs({**green, 'contract-bc': 'skipped'}, **out)))
        # The skip is excused by the plan's explicit `false` alone: without it the gate still requires the lane.
        unexplained = {key: value for key, value in out.items() if key != 'contract_bc_provisioned'}
        self.assertTrue(any('required contract gate' in e for e in policy.gate_errors(needs({**green, 'contract-bc': 'skipped'}, **unexplained))))
        # Provisioned, the lane is planned and blocks like every other.
        provisioned = policy.plan_outputs(support, 'all', bc_provisioned=True)
        self.assertEqual('true', provisioned['has_contract_bc'])
        self.assertTrue(any('contract_bc: required lane' in e for e in policy.gate_errors(needs({**green, 'contract-bc': 'skipped'}, **provisioned))))

    def test_the_plan_step_reads_the_bc_host_variables(self):
        doc = ci_doc()
        doc['jobs']['changes']['steps'][0]['env'].pop('BC_HOST_PYTHON')
        self.assertTrue(any('BC_HOST_PYTHON' in e for e in policy.check_ci(doc, ROOT)))
        doc = ci_doc()
        del doc['jobs']['changes']['outputs']['contract_bc_provisioned']
        self.assertTrue(any('contract_bc_provisioned' in e for e in policy.check_ci(doc, ROOT)))

    def test_host_exact_inventory_runtime_and_readonly_tool(self):
        import hashlib
        import os
        import subprocess
        import sys
        spec = importlib.util.spec_from_file_location('trusted_host', ROOT / 'scripts/release/Contract/trusted-host.py')
        host = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(host)
        with tempfile.TemporaryDirectory() as tmp:
            d = Path(tmp)
            tool = d / 'tool'
            tool.mkdir()
            subprocess.run(['git', 'init', '-q', str(tool)], check=True)
            (tool / 'helper').write_text('approved')
            (tool / 'composer.lock').write_text('lock')
            (tool / 'vendor').mkdir()
            (tool / 'vendor/autoload.php').write_text('<?php')
            import shutil
            release = tool / 'scripts/release'
            (release / 'Contract').mkdir(parents=True)
            shutil.copy(ROOT / 'scripts/release/bc-check.php', release / 'bc-check.php')
            for file in (ROOT / 'scripts/release/Contract').glob('*.php'):
                shutil.copy(file, release / 'Contract' / file.name)
            for args in (['add', '.'], ['-c', 'user.name=t', '-c', 'user.email=t@t', '-c', 'commit.gpgsign=false', 'commit', '-qm', 'fixture']):
                subprocess.run(['git', '-C', str(tool)] + args, check=True)
            rev = subprocess.check_output(['git', '-C', str(tool), 'rev-parse', 'HEAD'], text=True).strip()
            # This pin is PHP 8.4; the 8.5 CI leg has no php8.4 binary and must not approve a 8.5 runtime as 8.4.
            version = subprocess.check_output(['php', '-r', 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;'], text=True).strip()
            if version != '8.4':
                self.skipTest('trusted-host runtime pin is PHP 8.4')
            # Fixture setup uses source php84; bootstrap itself receives a separately approved absolute binary.
            php = subprocess.check_output([str(ROOT / 'scripts/php84'), 'php', '-r', 'echo PHP_BINARY;'], text=True)
            php = str(Path(php).resolve())
            env = {'PATH': '/usr/bin:/bin', 'BC_PYTHON': sys.executable}
            probe = 'echo json_encode(["version"=>PHP_VERSION,"ini"=>php_ini_loaded_file(),"scanned"=>php_ini_scanned_files(),"extensions"=>get_loaded_extensions()]);'
            config = json.loads(subprocess.check_output([php, '-r', probe], env=env))
            names = [config['ini']] if config['ini'] else []
            names += [n.strip() for n in (config['scanned'] or '').split(',') if n.strip()]
            approval = d / 'runtime.json'
            approval.write_text(json.dumps({'php': php, 'sha256': host.digest(Path(php)), 'configuration': config, 'config_files': {n: host.digest(Path(n)) for n in names}, 'environment': env}))
            sums = d / 'SHA256SUMS'
            names = sorted(p.relative_to(tool).as_posix() for p in tool.rglob('*') if p.is_file() and '.git' not in p.parts)
            sums.write_text(''.join(host.digest(tool / n) + '  ' + n + '\n' for n in names))
            approved_runtime = host.digest(approval)
            verify = lambda: host.verify(str(tool), rev, str(sums), str(approval), approved_runtime)
            for path in (tool / 'helper', tool / 'composer.lock', tool / 'vendor/autoload.php'):
                original = path.read_bytes()
                path.write_bytes(b'tampered')
                with self.assertRaises(ValueError): verify()
                path.write_bytes(original)
            extra = tool / 'untracked'
            extra.write_text('not listed')
            with self.assertRaises(ValueError): verify()
            extra.unlink()
            extra.symlink_to(tool / 'helper')
            with self.assertRaises(ValueError): verify()
            extra.unlink()
            helper = tool / 'helper'
            helper.unlink()
            with self.assertRaises(ValueError): verify()
            helper.write_text('approved')
            original = approval.read_bytes()
            approval.write_bytes(original + b' ')
            with self.assertRaises(ValueError): verify()
            approval.unlink()
            with self.assertRaises(FileNotFoundError): verify()
            approval.write_bytes(original)
            # Read-only tool files/directories: verification and direct PHP execution need no shim writes.
            for path in tool.rglob('*'):
                if '.git' not in path.parts: path.chmod(0o555 if path.is_dir() else 0o444)
            tool.chmod(0o555)
            binary, approved_env = verify()
            self.assertEqual('8.4', subprocess.check_output([binary, '-r', 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;'], env=approved_env, cwd=tmp, text=True))
            checked = subprocess.run([binary, str(release / 'bc-check.php')], env=approved_env, cwd=tmp, capture_output=True, text=True)
            self.assertEqual(2, checked.returncode)
            self.assertIn('missing --root', checked.stdout)
            self.assertFalse((tool / 'build').exists())
            tool.chmod(0o755)
            for path in tool.rglob('*'):
                if path.is_dir() and '.git' not in path.parts: path.chmod(0o755)
            candidate = d / 'candidate'
            candidate.mkdir()
            marker = d / 'executed'
            (candidate / 'hashlib.py').write_text('raise RuntimeError("candidate module executed")')
            attack_env = dict(os.environ, PYTHONPATH=str(candidate), BC_TOOL_ROOT=str(tool), BC_TOOL_REV=rev, BC_SHA256SUMS=str(d / 'missing'), BC_RUNTIME_APPROVAL=str(approval), BC_RUNTIME_APPROVAL_SHA256=approved_runtime)
            isolated = subprocess.run([sys.executable, '-I', str(ROOT / 'scripts/release/Contract/trusted-host.py')], cwd=candidate, env=attack_env, capture_output=True, text=True)
            self.assertEqual(2, isolated.returncode)
            self.assertIn('untrusted_checker', isolated.stdout)
            self.assertNotIn('candidate module executed', isolated.stderr)


if __name__ == '__main__':
    unittest.main()


class PinPolicyTest(unittest.TestCase):
    sha = '1234567890abcdef1234567890abcdef12345678'
    digest = 'sha256:' + '1a' * 32

    def doc(self, step=None):
        return {'permissions': {'contents': 'read'}, 'jobs': {'check': {'steps': [step] if step else []}}}

    def test_pin_annotated_chain_ends_in_commit(self):
        chain = [{'url': 'https://api.github.com/repos/o/r/git/ref/tags/v1', 'object': {'type': 'tag', 'sha': 'a' * 40}},
                 {'url': 'https://api.github.com/repos/o/r/git/tags/' + 'a' * 40, 'object': {'type': 'tag', 'sha': 'b' * 40}},
                 {'url': 'https://api.github.com/repos/o/r/git/tags/' + 'b' * 40, 'object': {'type': 'commit', 'sha': self.sha}}]
        self.assertEqual(self.sha, policy.pin_commit(chain))
        foreign = copy.deepcopy(chain)
        foreign[1]['url'] = foreign[1]['url'].replace('/o/r/', '/other/repo/')
        with self.assertRaises(ValueError): policy.pin_commit(foreign)
        for broken in (chain[:-1], [], [dict(chain[-1], object={'type': 'tree', 'sha': self.sha})], [chain[0], chain[-1]]):
            with self.assertRaises(ValueError): policy.pin_commit(broken)

    def test_pin_local_uses_and_remote_reusable(self):
        for ref in ('./local/action', './.github/workflows/reuse.yml', 'owner/repo/.github/workflows/x.yml@' + self.sha):
            self.assertEqual([], policy.check_pins('x', self.doc({'uses': ref})))
        for ref in ('owner/repo@v4', 'owner/repo@' + self.sha[:12], './a/../bad'):
            self.assertTrue(policy.check_pins('x', self.doc({'uses': ref})))

    def test_pin_docker_action_digest(self):
        self.assertEqual([], policy.check_pins('x', self.doc({'uses': 'docker://alpine@' + self.digest})))
        self.assertTrue(policy.check_pins('x', self.doc({'uses': 'docker://alpine:latest'})))

    def test_pin_services_and_job_containers(self):
        doc = self.doc(); job = doc['jobs']['check']
        job['services'] = {'db': {'image': 'postgres@' + self.digest}}
        job['container'] = 'node@' + self.digest
        self.assertEqual([], policy.check_pins('x', doc))
        job['services']['db']['image'] = 'postgres:16'
        self.assertTrue(policy.check_pins('x', doc))
        pinned = 'postgres:18-alpine@sha256:' + 'ab' * 32
        other = 'mysql:9.7@sha256:' + 'cd' * 32
        job['services']['db']['image'] = "${{ matrix.engine == 'pgsql' && '%s' || '%s' }}" % (pinned, other)
        self.assertEqual([], policy.check_pins('x', doc))
        job['services']['db']['image'] = "${{ matrix.engine == 'pgsql' && 'postgres:16' || '%s' }}" % other
        self.assertTrue(policy.check_pins('x', doc))
        job['container'] = {'image': 'node:22'}
        self.assertEqual(2, len(policy.check_pins('x', doc)))

    def test_pin_multistage_repeated_from_and_malformed_digest(self):
        good = 'FROM node@' + self.digest + ' AS deps\nFROM node@' + self.digest + ' AS runtime\nFROM deps AS reused\nFROM scratch\n'
        self.assertEqual([], policy.check_docker_pins(good))
        self.assertEqual(1, len(policy.check_docker_pins(good.replace('FROM node@' + self.digest + ' AS runtime', 'FROM node:22 AS runtime'))))
        for suffix in ('abc', 'g' * 64, 'a' * 63, 'a' * 65, '${DIGEST}'):
            self.assertFalse(policy.pinned_image('node@sha256:' + suffix))
            self.assertTrue(policy.check_docker_pins('FROM node@sha256:' + suffix))

    def test_pin_checkout_permissions_and_npm_lock_command(self):
        checkout = {'uses': 'actions/checkout@' + self.sha, 'with': {'persist-credentials': False}}
        doc = self.doc(checkout)
        self.assertEqual([], policy.check_pins('x', doc))
        checkout['with']['persist-credentials'] = True
        self.assertTrue(policy.check_pins('x', doc))
        doc['jobs']['check']['steps'].append({'uses': 'changesets/action@' + self.sha})
        self.assertEqual([], policy.check_pins('x', doc))
        doc['permissions'] = {'contents': 'write'}
        self.assertTrue(policy.check_pins('x', doc))
        doc['permissions'] = {}
        doc['jobs']['check']['permissions'] = {'id-token': 'write'}
        self.assertTrue(policy.check_pins('x', doc))
        self.assertTrue(policy.check_pins('x', self.doc({'run': 'npm install'})))
        self.assertEqual([], policy.check_pins('x', self.doc({'run': 'npm ci'})))

    def test_pin_version_comment_and_docker_run_shortcuts(self):
        ref = 'owner/repo@' + self.sha
        self.assertTrue(policy.check_pins('x', self.doc({'uses': ref}), 'uses: ' + ref))
        self.assertEqual([], policy.check_pins('x', self.doc({'uses': ref}), 'uses: ' + ref + ' # v1.2.3'))
        self.assertTrue(policy.check_pins('x', self.doc({'run': 'docker run --rm rhysd/actionlint:1.7.7'})))
        self.assertEqual([], policy.check_pins('x', self.doc({'run': 'docker run --rm rhysd/actionlint:1.7.7@' + self.digest})))


    def test_pin_docker_run_image_argument_short_names_and_options(self):
        for command in (
            'docker run --rm node:22-slim node --version',
            'docker run postgres',
            'docker run --name pg --network host postgres:16-alpine',
            'docker run -it -v "$PWD:/repo" -w /repo node:22-slim node --version',
            'docker run --env IMAGE=example/unrelated:tag --entrypoint /bin/sh node',
            'docker run --platform=linux/amd64 --name=lint rhysd/actionlint:1.7.7',
            'docker run -- example/unqualified',
        ):
            with self.subTest(command=command):
                self.assertTrue(policy.check_pins('x', self.doc({'run': command})), command)
        for prefix in (
            'docker run --rm ',
            'docker run --platform linux/amd64 --network=host ',
            'docker run -itv "$PWD:/repo" -w/repo ',
            'docker run --env IMAGE=example/unrelated:tag --entrypoint /bin/sh ',
            'docker run -- ',
        ):
            for image in ('node', 'node:22-slim', 'registry.example:5000/team/tool:v1'):
                command = prefix + image + '@' + self.digest + ' node --version'
                with self.subTest(command=command):
                    self.assertEqual([], policy.check_pins('x', self.doc({'run': command})))

    def test_pin_docker_run_checks_each_actual_image_and_not_command_arguments(self):
        good = 'docker run --rm node@' + self.digest + ' echo rhysd/actionlint:1.7.7'
        self.assertEqual([], policy.check_pins('x', self.doc({'run': good})))
        self.assertTrue(policy.check_pins('x', self.doc({'run': good + ' && docker run --rm postgres'})))
        for command in ('docker run --unknown-option value node@' + self.digest, 'docker run --rm', 'docker run -v'):
            with self.subTest(command=command):
                self.assertTrue(policy.check_pins('x', self.doc({'run': command})))


class TrustedManifestPinTest(unittest.TestCase):
    """Synthetic TOOL/candidate fixtures prove source selection and failure handling only."""

    def wrapper(self):
        spec = importlib.util.spec_from_file_location('pin_openapi', ROOT / 'scripts/release/Contract/openapi-check.py')
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        return module

    def manifest(self):
        return json.loads((ROOT / 'release/tool-pins.json').read_text())

    def put(self, root, content):
        path = root / 'release/tool-pins.json'
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(content)
        return path

    def test_pin_manifest_approved_tool_source_ignores_candidate_and_environment(self):
        import os
        from unittest.mock import patch
        module = self.wrapper()
        approved = self.manifest()
        expected = approved['images']['tufin/oasdiff:v1.33.0']['image']
        with tempfile.TemporaryDirectory() as tmp:
            tool, candidate = Path(tmp) / 'T', Path(tmp) / 'S'
            self.put(tool, json.dumps(approved))
            bad = copy.deepcopy(approved)
            bad['images']['tufin/oasdiff:v1.33.0']['image'] = 'attacker/fake:latest'
            candidate_manifest = self.put(candidate, json.dumps(bad))
            with patch.object(module, 'TOOL', tool), patch.dict(os.environ, {'BC_TOOL_ROOT': str(candidate), 'BC_SOURCE_ROOT': str(candidate), 'BC_TOOL_PINS': str(candidate_manifest)}):
                self.assertEqual(expected, module.tool_image())
                (tool / 'release/tool-pins.json').unlink()
                with self.assertRaises((ValueError, OSError)): module.tool_image()

    def test_pin_manifest_missing_malformed_and_schema_fail_closed(self):
        from unittest.mock import patch
        module = self.wrapper()
        invalid = ('not json', '[]', 'null', '{}', '{"schema_version": true, "images": {}}',
                   '{"schema_version": 2, "images": {}}', '{"schema_version": 1, "images": []}')
        with tempfile.TemporaryDirectory() as tmp, patch.object(module, 'TOOL', Path(tmp)):
            with self.assertRaises((ValueError, OSError)): module.tool_image()
            for text in invalid:
                self.put(Path(tmp), text)
                with self.assertRaises(ValueError, msg=text): module.tool_image()

    def test_pin_manifest_digest_image_tag_and_missing_entry_negatives(self):
        from unittest.mock import patch
        module = self.wrapper()
        with tempfile.TemporaryDirectory() as tmp, patch.object(module, 'TOOL', Path(tmp)):
            changes = ({'digest': 'sha256:bad'}, {'digest': 'sha256:' + 'g' * 64},
                       {'digest': 'sha256:' + 'a' * 64}, {'image': 'tufin/oasdiff:v1.33.0'},
                       {'image': 'attacker/oasdiff@sha256:' + 'a' * 64}, {'tag': 'tufin/oasdiff:latest'},
                       {'digest': None}, {'image': None})
            for change in changes:
                doc = self.manifest()
                doc['images']['tufin/oasdiff:v1.33.0'].update(change)
                self.put(Path(tmp), json.dumps(doc))
                with self.assertRaises(ValueError, msg=str(change)): module.tool_image()
            for entry in (None, [], {}, 'floating'):
                doc = self.manifest()
                doc['images'] = {} if entry is None else {'tufin/oasdiff:v1.33.0': entry}
                self.put(Path(tmp), json.dumps(doc))
                with self.assertRaises(ValueError): module.tool_image()
            doc = self.manifest()
            doc['images']['tufin/oasdiff:v1.32.0'] = copy.deepcopy(doc['images']['tufin/oasdiff:v1.33.0'])
            self.put(Path(tmp), json.dumps(doc))
            with self.assertRaises(ValueError): module.tool_image()

    def test_pin_manifest_symlink_cannot_redirect_to_candidate(self):
        from unittest.mock import patch
        module = self.wrapper()
        with tempfile.TemporaryDirectory() as tmp:
            tool, candidate = Path(tmp) / 'T', Path(tmp) / 'S'
            path = self.put(candidate, json.dumps(self.manifest()))
            (tool / 'release').mkdir(parents=True)
            (tool / 'release/tool-pins.json').symlink_to(path)
            with patch.object(module, 'TOOL', tool):
                with self.assertRaises(ValueError): module.tool_image()

    def test_pin_manifest_parser_origin_guard_precedes_import_and_manifest(self):
        import types
        from unittest.mock import patch
        module = self.wrapper()
        with patch.dict('os.environ', {'BC_REQUIRE_TOOL_PARSER': '1'}), \
             patch('importlib.util.find_spec', return_value=types.SimpleNamespace(origin='/candidate/yaml/__init__.py')), \
             patch.object(module, 'tool_image') as image, patch.object(module.subprocess, 'run') as process:
            with self.assertRaisesRegex(ValueError, 'parser is outside approved T'):
                module.run('/candidate', 'a' * 40, {'exit': 0, 'lines': {}})
            image.assert_not_called()
            process.assert_not_called()

    def test_pin_manifest_real_consumer_argv_and_error_exit_without_docker(self):
        import subprocess
        import sys
        from unittest.mock import patch
        module = self.wrapper()
        expected = self.manifest()['images']['tufin/oasdiff:v1.33.0']['image']
        report = {'exit': 0, 'lines': {line: {'admission': 'compared', 'base': 'approved-base'} for line in module.SPECS}}
        with patch.dict('os.environ', {'BC_REQUIRE_TOOL_PARSER': '0', 'BC_OASDIFF_BIN': ''}), \
             patch.object(module, 'closure'), patch.object(module.subprocess, 'check_output', return_value='b' * 40), \
             patch.object(module.subprocess, 'run', return_value=subprocess.CompletedProcess([], 0)) as process:
            observed = module.run('/candidate', 'a' * 40, report)
            self.assertEqual(0, observed['exit'])
            self.assertEqual(1, process.call_count)
            for call in process.call_args_list:
                argv = call.args[0]
                self.assertEqual(['docker', 'run', '--rm'], argv[:3])
                self.assertEqual(expected, argv[5])
        # Only run the wrapper's error path; a missing TOOL manifest must prevent any Docker/Git operation.
        with tempfile.TemporaryDirectory() as tmp:
            tool = Path(tmp) / 'T'
            script = tool / 'scripts/release/Contract/openapi-check.py'
            script.parent.mkdir(parents=True)
            script.write_bytes((ROOT / 'scripts/release/Contract/openapi-check.py').read_bytes())
            candidate = Path(tmp) / 'S'
            self.put(candidate, json.dumps(self.manifest()))
            report_path = Path(tmp) / 'report.json'
            report_path.write_text(json.dumps(report))
            result = subprocess.run([sys.executable, '-I', str(script), str(candidate), 'a' * 40, str(report_path)],
                                    capture_output=True, text=True, env={'PATH': '/usr/bin:/bin'})
            self.assertEqual(2, result.returncode)
            error = json.loads(result.stdout)
            self.assertEqual('not_checked', error['status'])
            self.assertFalse(error['actual_runtime_qualification'])


class ScaWorkflowTest(unittest.TestCase):
    def test_sca_required_even_for_docs_only_and_blocks_all_non_success(self):
        for status in ('failure', 'cancelled', 'skipped', 'missing'):
            doc = needs({'sca': status}, skip_reason='docs-only')
            self.assertTrue(any('sca:' in e for e in policy.gate_errors(doc)))
        skipped = {policy.lane_job(lane): 'skipped' for lane in policy.LANES}
        self.assertEqual([], policy.gate_errors(needs(skipped, skip_reason='docs-only')))

    def test_sca_approval_capture_and_gate_cannot_be_removed_or_bypassed(self):
        actual = policy.load_workflow(ROOT / '.github/workflows/ci.yml')['jobs']['sca']
        self.assertEqual([], policy.check_sca(actual))
        for key,value in (('if','false'), ('continue-on-error',True), ('env',{})):
            broken = copy.deepcopy(actual); broken[key] = value
            self.assertTrue(policy.check_sca(broken))
        for bypass in ({'if':'false'}, {'continue-on-error':True}):
            broken = copy.deepcopy(actual)
            for step in broken['steps']:
                if 'scripts/ci/audit-gate.py' in str(step.get('run','')): step.update(bypass)
            self.assertTrue(policy.check_sca(broken))

    # --- One accepted artifact per release flow --------- (npm tgz, OCI digest, PHP prepared record) -----------------
    def artifact_doc(self, name):
        return policy.load_workflow(ROOT / '.github/workflows' / name)

    def artifact_errors(self, name, doc):
        return policy.check_artifacts(name, doc, json.dumps(doc))

    def test_artifact_repository_publishers_satisfy_the_single_artifact_rules(self):
        for name in ('monorepo-split.yml', 'release-npm.yml'):
            with self.subTest(workflow=name):
                self.assertEqual([], self.artifact_errors(name, self.artifact_doc(name)))

    def test_artifact_npm_is_packed_once_and_the_publisher_consumes_the_same_tgz(self):
        base = self.artifact_doc('release-npm.yml')
        self.assertIn('pack', base['jobs'])
        for label, mutate in {
            'publisher repacks': lambda d: d['jobs']['release']['steps'].append({'run': 'npm pack --workspace @vaulter/vue'}),
            'publisher rebuilds': lambda d: d['jobs']['release']['steps'].append({'run': 'npm run build'}),
            'publisher installs': lambda d: d['jobs']['release']['steps'].append({'run': 'npm ci'}),
            'publisher publishes without the gate': lambda d: d['jobs']['release']['steps'].__setitem__(slice(None), [s for s in d['jobs']['release']['steps'] if 'artifact-gate.py' not in json.dumps(s)]),
            'secret before verify': lambda d: d['jobs']['release']['steps'].insert(0, {'run': 'true', 'env': {'NODE_AUTH_TOKEN': '${{ secrets.NPM_TOKEN }}'}}),
            'secret in the verify step': lambda d: d['jobs']['release']['steps'][next(i for i, s in enumerate(d['jobs']['release']['steps']) if 'artifact-gate.py npm' in str(s.get('run', '')))]['env'].update(NODE_AUTH_TOKEN='${{ secrets.NPM_TOKEN }}'),
            'lifecycle scripts run with the secret': lambda d: [s.update(run=s['run'].replace(' --ignore-scripts', '')) for s in d['jobs']['release']['steps'] if 'npm publish' in str(s.get('run', ''))],
            'publish step also builds': lambda d: [s.update(run=s['run'] + '\nnpm run build') for s in d['jobs']['release']['steps'] if 'npm publish' in str(s.get('run', ''))],
            'compare-only gate without the approval': lambda d: [s.update(run=s['run'].replace('--approval release-evidence/artifact-approval.json', '--expect-sha256 abc')) for s in d['jobs']['release']['steps'] if 'artifact-gate.py npm' in str(s.get('run', ''))],
            'approval hash computed in the job': lambda d: [s['env'].update(VAULTER_ARTIFACT_APPROVAL_SHA256='${{ env.COMPUTED }}') for s in d['jobs']['release']['steps'] if 'artifact-gate.py npm' in str(s.get('run', ''))],
            'verify step drops channel and visibility': lambda d: [s.update(run=s['run'].replace('--channel', '--nochannel').replace('--visibility', '--novisibility')) for s in d['jobs']['release']['steps'] if 'artifact-gate.py npm' in str(s.get('run', ''))],
            'publish ignores the verified access': lambda d: [s.update(run=s['run'].replace('--access "${access}"', '--access public')) for s in d['jobs']['release']['steps'] if 'npm publish' in str(s.get('run', ''))],
            'approval hash missing': lambda d: [s['env'].pop('VAULTER_ARTIFACT_APPROVAL_SHA256') for s in d['jobs']['release']['steps'] if 'artifact-gate.py npm' in str(s.get('run', ''))],
            'publisher publishes by changesets': lambda d: d['jobs']['release']['steps'].append({'uses': 'changesets/action@a45c4d594aa4e2c509dc14a9f2b3b67ba3780d0d', 'with': {'publish': 'npm run release'}}),
            'pack job holds the registry token': lambda d: d['jobs']['pack'].update(env={'NODE_AUTH_TOKEN': '${{ secrets.NPM_TOKEN }}'}),
            'pack job may mint an OIDC token': lambda d: d['jobs']['pack'].update(permissions={'contents': 'read', 'id-token': 'write'}),
            'publisher drops OIDC id-token permission': lambda d: d['jobs']['release'].update(permissions={'contents': 'read'}),
            'publisher falls back to NPM_TOKEN secret': lambda d: d['jobs']['release']['steps'][-1].update(env={'NODE_AUTH_TOKEN': '${{ secrets.NPM_TOKEN }}'}),
            'publisher disables npm provenance': lambda d: [s.update(run=s['run'].replace('--provenance', '--provenance=false')) for s in d['jobs']['release']['steps'] if 'npm publish' in str(s.get('run', ''))],
            'publisher drops origin/main lineage check': lambda d: d['jobs']['release']['steps'].__setitem__(slice(None), [s for s in d['jobs']['release']['steps'] if 'merge-base --is-ancestor' not in str(s.get('run', ''))]),
            'publisher drops fetch-depth 0 for merge-base': lambda d: [s['with'].pop('fetch-depth', None) for s in d['jobs']['release']['steps'] if 'actions/checkout@' in str(s.get('uses', ''))],
            'publisher does not need pack': lambda d: d['jobs']['release'].update(needs='route'),
            'route download omits run-id': lambda d: [s['with'].pop('run-id', None) for s in d['jobs']['route']['steps'] if (s.get('with') or {}).get('name') == 'release-qualification'],
            'release download omits run-id': lambda d: [s['with'].pop('run-id', None) for s in d['jobs']['release']['steps'] if (s.get('with') or {}).get('name') == 'release-qualification'],
            'release downloads npm-pack before checkout': lambda d: d['jobs']['release']['steps'].insert(0, d['jobs']['release']['steps'].pop(1)),
            'release approval reuses qualification_run_id': lambda d: [s['env'].update(APPROVAL_RUN_ID='${{ inputs.qualification_run_id }}') for s in d['jobs']['release']['steps'] if '--require-approval npm' in str(s.get('run', ''))],
            'route weekly lookup accepts --extra-workflow': lambda d: [s.update(run=s['run'] + ' --extra-workflow "${TRUSTED_WORKFLOW}"') for s in d['jobs']['route']['steps'] if 'resolve-qualification-run.py' in str(s.get('run', ''))],
            'pack weekly lookup accepts --extra-workflow': lambda d: [s.update(run=s['run'] + ' --extra-workflow "${TRUSTED_WORKFLOW}"') for s in d['jobs']['pack']['steps'] if 'resolve-qualification-run.py' in str(s.get('run', ''))],
            'release weekly lookup accepts --extra-workflow': lambda d: [s.update(run=s['run'] + ' --extra-workflow "${TRUSTED_WORKFLOW}"') for s in d['jobs']['release']['steps'] if 'resolve-qualification-run.py' in str(s.get('run', '')) and '--require-line npm-vue' in str(s.get('run', ''))],
            'release combines --require-line npm-vue into approval lookup': lambda d: [s.update(run=s['run'].replace('--require-approval npm', '--require-line npm-vue --require-approval npm')) for s in d['jobs']['release']['steps'] if '--require-approval npm' in str(s.get('run', ''))],
            'release verify omits weekly --qualification receipt': lambda d: [s.update(run=s['run'].replace('--qualification "qualification-evidence/${line}.json"', '')) for s in d['jobs']['release']['steps'] if 'artifact-gate.py npm' in str(s.get('run', ''))],
            'approval_run_id dispatch input removed': lambda d: (d[True] if True in d else d['on'])['workflow_dispatch']['inputs'].pop('approval_run_id', None),
            'resolve-qualification-run removed': lambda d: d['jobs']['route']['steps'].__setitem__(slice(None), [s for s in d['jobs']['route']['steps'] if 'resolve-qualification-run.py' not in str(s.get('run', ''))]),
            'version job holds the registry token': lambda d: d['jobs']['version-pr'].update(env={'NODE_AUTH_TOKEN': '${{ secrets.NPM_TOKEN }}'}),
        }.items():
            with self.subTest(case=label):
                doc = copy.deepcopy(base)
                mutate(doc)
                self.assertTrue(self.artifact_errors('release-npm.yml', doc), label)

    def test_release_oci_enforces_cosign_ge_3_0_2_digest_and_approval_gate(self):
        base = self.artifact_doc('release-oci.yml')
        self.assertEqual([], policy.check_oci('release-oci.yml', base))
        sign_steps = lambda d: d['jobs']['sign']['steps']
        qualify_steps = lambda d: d['jobs']['qualify']['steps']
        for label, mutate in {
            'qualification_run_id input removed': lambda d: d[True]['workflow_dispatch']['inputs'].pop('qualification_run_id', None) if True in d else d['on']['workflow_dispatch']['inputs'].pop('qualification_run_id', None),
            'qualify mints id-token': lambda d: d['jobs']['qualify'].update(permissions={'contents': 'read', 'id-token': 'write'}),
            'qualify omits run-id on download': lambda d: [s['with'].pop('run-id', None) for s in qualify_steps(d) if (s.get('with') or {}).get('name') == 'release-qualification'],
            'qualify gate omits --image-ref': lambda d: [s.update(run=s['run'].replace('--image-ref "${IMAGE_REF}"', '')) for s in qualify_steps(d) if 'artifact-gate.py oci' in str(s.get('run', ''))],
            'sign omits qualify dependency': lambda d: d['jobs']['sign'].update(needs=[]),
            'sign omits id-token: write': lambda d: d['jobs']['sign'].update(permissions={'contents': 'read'}),
            'sign omits run-id on download': lambda d: [s['with'].pop('run-id', None) for s in sign_steps(d) if (s.get('with') or {}).get('name') == 'release-qualification'],
            'sign resolves run after download': lambda d: sign_steps(d).__setitem__(slice(None), [s for s in sign_steps(d) if 'resolve-qualification-run.py' not in str(s.get('run', ''))]),
            'cosign installer removed': lambda d: sign_steps(d).__setitem__(slice(None), [s for s in sign_steps(d) if 'cosign-installer' not in str(s.get('uses', ''))]),
            'cosign version downgraded below 3.0.2': lambda d: [s['with'].update({'cosign-release': 'v3.0.1'}) for s in sign_steps(d) if 'cosign-installer' in str(s.get('uses', ''))],
            'artifact-gate oci removed before cosign sign': lambda d: sign_steps(d).__setitem__(slice(None), [s for s in sign_steps(d) if 'artifact-gate.py oci' not in str(s.get('run', ''))]),
            'sign gate omits --image-ref': lambda d: [s.update(run=s['run'].replace('--image-ref "${IMAGE_REF}"', '')) for s in sign_steps(d) if 'artifact-gate.py oci' in str(s.get('run', ''))],
            'registry allowlist removed before docker login': lambda d: [s.update(run=s['run'].replace('ghcr.io)', 'other.invalid)')) for s in sign_steps(d) if 'cosign sign' in str(s.get('run', ''))],
            'merge-base check removed before cosign sign': lambda d: sign_steps(d).__setitem__(slice(None), [s for s in sign_steps(d) if 'merge-base --is-ancestor' not in str(s.get('run', ''))]),
            'signs without @sha256 digest': lambda d: [s.update(run=s['run'].replace('@${DIGEST}', ':latest')) for s in sign_steps(d) if 'cosign sign' in str(s.get('run', ''))],
        }.items():
            with self.subTest(case=label):
                doc = copy.deepcopy(base)
                mutate(doc)
                self.assertTrue(policy.check_oci('release-oci.yml', doc), label)

    def test_e2e_documents_and_vue_bundle_budget_are_required_in_ci_and_weekly_full(self):
        for name in ('ci.yml', 'weekly-full.yml'):
            doc = policy.load_workflow(ROOT / '.github' / 'workflows' / name)
            self.assertIn('e2e-documents', doc['jobs'], name)
            self.assertEqual(['sqlite', 'pgsql'], doc['jobs']['e2e-documents']['strategy']['matrix']['engine'])
            broken = copy.deepcopy(doc)
            broken['jobs']['vue']['steps'] = [s for s in broken['jobs']['vue']['steps'] if 'budget:check' not in str(s.get('run', ''))]
            errors = policy.check_ci(broken, ROOT) if name == 'ci.yml' else policy.check_weekly(broken, ROOT)
            self.assertTrue(any('budget' in e for e in errors), (name, errors))
            # Mutable tag or HEAD-only Packman selection must be refused.
            for bad_cmd in (
                'PACKMAN_REF="$(git -C ../packman rev-parse --verify \'HEAD^{commit}\')"\nexport PACKMAN_REF\nbash e2e/consumers/documents-basic/run.sh',
                'PACKMAN_REF="$(git -C ../packman rev-parse --verify refs/tags/v0.1.1)"\nexport PACKMAN_REF\nbash e2e/consumers/documents-basic/run.sh',
            ):
                bad_e2e = copy.deepcopy(doc)
                for step in bad_e2e['jobs']['e2e-documents']['steps']:
                    if 'e2e/consumers/documents-basic/run.sh' in str(step.get('run', '')):
                        step['run'] = bad_cmd
                e2e_errors = policy.check_e2e_documents(name, bad_e2e['jobs']['e2e-documents'])
                self.assertTrue(any('909b7472e57af20eb65e85bbc7434a2c912655bb' in e for e in e2e_errors), (name, e2e_errors))
        self.assertIn('e2e-documents: required lane is failure', policy.gate_errors(needs({'vue': 'success', 'e2e-documents': 'failure'}, has_vue='true')))
        vue_pkg = json.loads((ROOT / 'packages' / 'vue' / 'package.json').read_text(encoding='utf-8'))
        self.assertIs(True, vue_pkg['publishConfig']['provenance'])

    def test_artifact_php_publisher_consumes_the_prepared_record_after_the_external_approval(self):
        base = self.artifact_doc('monorepo-split.yml')
        steps = lambda d: d['jobs']['split']['steps']
        gate = lambda d: next(i for i, s in enumerate(steps(d)) if '--require-approved' in str(s.get('run', '')))
        for label, mutate in {
            'second build in the publisher': lambda d: steps(d).append({'run': 'php scripts/release/build-artifacts.php --version=1.0.0 --out=x'}),
            'force push': lambda d: steps(d).append({'run': 'git push --force origin main'}),
            'no approval gate': lambda d: steps(d).pop(gate(d)),
            'credential before the gate': lambda d: steps(d).insert(0, {'run': 'true', 'env': {'T': '${{ secrets.GH_ACCESS_TOKEN }}'}}),
            'hash derived in the job': lambda d: steps(d)[gate(d)]['env'].update(VAULTER_PREPARED_APPROVAL_SHA256='${{ env.COMPUTED }}'),
            'prepare job holds the credential': lambda d: d['jobs']['prepare'].update(env={'T': '${{ secrets.GH_ACCESS_TOKEN }}'}),
            'split does not need prepare': lambda d: d['jobs']['split'].update(needs='route'),
        }.items():
            with self.subTest(case=label):
                doc = copy.deepcopy(base)
                mutate(doc)
                self.assertTrue(self.artifact_errors('monorepo-split.yml', doc), label)

    def run_artifact_gate(self, *args, pin=None, extra_env=None):
        import os, subprocess
        env = {k: v for k, v in os.environ.items() if k != 'VAULTER_ARTIFACT_APPROVAL_SHA256'}
        if pin is not None:
            env['VAULTER_ARTIFACT_APPROVAL_SHA256'] = pin
        env.update(extra_env or {})
        if args and args[0] == 'npm' and '--channel' not in args:
            args = (*args, '--channel', 'public', '--visibility', 'public')
        return subprocess.run(['python3', '-I', str(ROOT / 'scripts/release/artifact-gate.py'), *args], capture_output=True, text=True, env=env)

    def synthetic_tgz(self, directory, name='@vaulter/vue', version='1.0.0', extra=b''):
        import hashlib, base64, io, tarfile
        path = Path(directory) / 'pkg.tgz'
        with tarfile.open(path, 'w:gz') as tar:
            body = json.dumps({'name': name, 'version': version}).encode() + extra
            info = tarfile.TarInfo('package/package.json'); info.size = len(body)
            tar.addfile(info, io.BytesIO(body))
        data = path.read_bytes()
        return path, hashlib.sha256(data).hexdigest(), 'sha512-' + base64.b64encode(hashlib.sha512(data).digest()).decode()

    SOURCE = '5' * 40

    def approval_file(self, directory, artifacts, **top):
        """SYNTHETIC approval: the positive case proves the protocol only, it is never an owner grant."""
        import hashlib
        path = Path(directory) / 'approval.json'
        path.write_text(json.dumps({'status': 'approved', 'source_sha': self.SOURCE, 'artifacts': artifacts, **top}))
        return path, hashlib.sha256(path.read_bytes()).hexdigest()

    def npm_entry(self, sha, integrity, version='1.0.0'):
        return {'kind': 'npm', 'channel': 'public', 'visibility': 'public', 'version': version, 'tgz_sha256': sha, 'integrity': integrity, 'consumer_evidence_sha256': 'c' * 64}

    def test_artifact_gate_npm_publishes_only_the_tgz_the_authenticated_approval_accepted(self):
        with tempfile.TemporaryDirectory() as tmp:
            tgz, sha, integrity = self.synthetic_tgz(tmp)
            approval, pin = self.approval_file(tmp, {'npm': {'@vaulter/vue': self.npm_entry(sha, integrity)}})
            args = ('npm', '--tgz', str(tgz), '--approval', str(approval), '--source-sha', self.SOURCE)
            self.assertEqual(0, self.run_artifact_gate(*args, pin=pin).returncode)  # protocol positive, not an owner grant
            for label, kwargs in {'no protected hash': {'pin': None}, 'malformed hash': {'pin': 'xyz'}, 'uppercase hash': {'pin': pin.upper()},
                                  'wrong hash': {'pin': '0' * 64}, 'hash of the tgz instead of A': {'pin': sha}}.items():
                with self.subTest(case=label):
                    result = self.run_artifact_gate(*args, **kwargs)
                    self.assertEqual(1, result.returncode, result.stdout)
                    self.assertIn('refused', result.stderr)
            # forged BOTH candidate payload and matching command-line expectations, but no protected A: nothing to authenticate
            forged = self.run_artifact_gate('npm', '--tgz', str(tgz), '--expect-sha256', sha, '--expect-integrity', integrity)
            self.assertNotEqual(0, forged.returncode)
            self.assertNotIn('accepted', forged.stdout)
            # a self-asserted matching A without the protected hash of THOSE bytes
            self.assertEqual(1, self.run_artifact_gate(*args, pin=pin[::-1]).returncode)
            # same source, repacked bytes (a second pack after the approval): the old A cannot be inherited
            repacked, _, _ = self.synthetic_tgz(tmp, extra=b' ')
            self.assertEqual(1, self.run_artifact_gate('npm', '--tgz', str(repacked), '--approval', str(approval), '--source-sha', self.SOURCE, pin=pin).returncode)
            # A tampered after it was pinned
            approval.write_bytes(approval.read_bytes() + b' ')
            self.assertEqual(1, self.run_artifact_gate(*args, pin=pin).returncode)

    def test_artifact_gate_npm_refuses_incomplete_or_mismatched_approval_even_when_authenticated(self):
        with tempfile.TemporaryDirectory() as tmp:
            tgz, sha, integrity = self.synthetic_tgz(tmp)
            good = self.npm_entry(sha, integrity)
            cases = {
                'source SHA only (no artifact slots)': ({}, {}),
                'other package only': ({'npm': {'@vaulter/other': good}}, {}),
                'missing integrity': ({'npm': {'@vaulter/vue': {k: v for k, v in good.items() if k != 'integrity'}}}, {}),
                'missing consumer evidence': ({'npm': {'@vaulter/vue': {k: v for k, v in good.items() if k != 'consumer_evidence_sha256'}}}, {}),
                'other version': ({'npm': {'@vaulter/vue': self.npm_entry(sha, integrity, '1.0.1')}}, {}),
                'other sha256': ({'npm': {'@vaulter/vue': self.npm_entry('0' * 64, integrity)}}, {}),
                'other integrity': ({'npm': {'@vaulter/vue': self.npm_entry(sha, 'sha512-AAAA')}}, {}),
                'other kind': ({'npm': {'@vaulter/vue': {**good, 'kind': 'oci'}}}, {}),
                'pending status': ({'npm': {'@vaulter/vue': good}}, {'status': 'pending'}),
                'other source': ({'npm': {'@vaulter/vue': good}}, {'source_sha': '6' * 40}),
            }
            for label, (artifacts, top) in cases.items():
                with self.subTest(case=label):
                    approval, pin = self.approval_file(tmp, artifacts, **top)
                    result = self.run_artifact_gate('npm', '--tgz', str(tgz), '--approval', str(approval), '--source-sha', self.SOURCE, pin=pin)
                    self.assertEqual(1, result.returncode, result.stdout)
                    self.assertIn('refused', result.stderr)

    def test_artifact_gate_npm_enforces_weekly_qualification_receipt_identity(self):
        with tempfile.TemporaryDirectory() as tmp:
            tgz, sha, integrity = self.synthetic_tgz(tmp)
            approval, pin = self.approval_file(tmp, {'npm': {'@vaulter/vue': self.npm_entry(sha, integrity)}})
            receipt_path = Path(tmp) / 'npm-vue.json'
            valid_receipt = {
                'schema': 'vaulter.release-qualification/v1',
                'source_sha': self.SOURCE,
                'ci_gate': {'sha': self.SOURCE, 'conclusion': 'success'},
                'release_line': 'npm-vue',
                'channel': 'public',
                'artifacts': {'@vaulter/vue': {'version': '1.0.0', 'tgz_sha256': sha, 'integrity': integrity}},
            }
            receipt_path.write_text(json.dumps(valid_receipt))
            base = ('npm', '--tgz', str(tgz), '--qualification', str(receipt_path), '--release-line', 'npm-vue',
                    '--approval', str(approval), '--source-sha', self.SOURCE)
            self.assertEqual(0, self.run_artifact_gate(*base, pin=pin).returncode)
            for label, mutate in {
                'different version in weekly receipt': lambda r: r['artifacts']['@vaulter/vue'].update(version='1.0.1'),
                'missing version in weekly receipt': lambda r: r['artifacts']['@vaulter/vue'].pop('version'),
                'different sha256 in weekly receipt': lambda r: r['artifacts']['@vaulter/vue'].update(tgz_sha256='0' * 64),
                'different integrity in weekly receipt': lambda r: r['artifacts']['@vaulter/vue'].update(integrity='sha512-AAAA'),
                'different source_sha in weekly receipt': lambda r: r.update(source_sha='6' * 40),
                'failed ci_gate in weekly receipt': lambda r: r['ci_gate'].update(conclusion='failure'),
                'different release_line in weekly receipt': lambda r: r.update(release_line='php-public'),
            }.items():
                with self.subTest(case=label):
                    bad = copy.deepcopy(valid_receipt)
                    mutate(bad)
                    receipt_path.write_text(json.dumps(bad))
                    res = self.run_artifact_gate(*base, pin=pin)
                    self.assertEqual(1, res.returncode, res.stdout)
                    self.assertIn('refused', res.stderr)

    def test_artifact_gate_oci_promotes_only_the_digest_the_authenticated_approval_accepted(self):
        digest = 'sha256:' + 'a' * 64
        entry = {
            'kind': 'oci',
            'registry': 'ghcr.io',
            'repository': 'axiomasoft/vaulter-hub',
            'channel': 'private',
            'digest': digest,
            'platforms': ['linux/amd64', 'linux/arm64'],
            'sbom_sha256': 'c' * 64,
            'policy_sha256': 'd' * 64,
            'tool_sha256': 'e' * 64,
            'visibility': 'private',
        }
        base = [
            'oci', '--source-sha', self.SOURCE, '--image-ref', 'ghcr.io/axiomasoft/vaulter-hub', '--digest', digest,
            '--platforms', 'linux/arm64,linux/amd64', '--sbom-sha256', 'c' * 64,
            '--policy-sha256', 'd' * 64, '--tool-sha256', 'e' * 64, '--channel', 'private', '--visibility', 'private',
        ]
        with tempfile.TemporaryDirectory() as tmp:
            approval, pin = self.approval_file(tmp, {'oci': entry})
            verified = Path(tmp) / 'oci-verified.json'
            args = base + ['--approval', str(approval)]
            self.assertEqual(0, self.run_artifact_gate(*args, '--emit-verified', str(verified), pin=pin).returncode)  # protocol positive, not an owner grant
            self.assertEqual({'kind': 'oci', 'source_sha': self.SOURCE, 'registry': 'ghcr.io', 'repository': 'axiomasoft/vaulter-hub', 'image': 'ghcr.io/axiomasoft/vaulter-hub', 'digest': digest, 'channel': 'private', 'visibility': 'private'}, json.loads(verified.read_text()))
            self.assertEqual(1, self.run_artifact_gate(*args).returncode)
            self.assertEqual(1, self.run_artifact_gate(*args, pin='0' * 64).returncode)
            mutated = lambda flag, value: [value if i > 0 and args[i - 1] == flag else a for i, a in enumerate(args)]
            for label, argv in {
                'other registry': mutated('--image-ref', 'docker.io/axiomasoft/vaulter-hub'),
                'attacker registry': mutated('--image-ref', 'evil.example/axiomasoft/vaulter-hub'),
                'other repository': mutated('--image-ref', 'ghcr.io/axiomasoft/other'),
                'tag inside image-ref': mutated('--image-ref', 'ghcr.io/axiomasoft/vaulter-hub:1.0.0'),
                'digest inside image-ref': mutated('--image-ref', 'ghcr.io/axiomasoft/vaulter-hub@' + digest),
                'other channel': mutated('--channel', 'public'),
                'tag instead of digest': mutated('--digest', 'ghcr.io/x/y:1.0.0'), 'other digest': mutated('--digest', 'sha256:' + 'b' * 64),
                'platform set': mutated('--platforms', 'linux/amd64'), 'sbom': mutated('--sbom-sha256', 'f' * 64),
                'policy': mutated('--policy-sha256', 'f' * 64), 'tool': mutated('--tool-sha256', 'f' * 64),
                'private to a public destination': mutated('--visibility', 'public'), 'private to an unprobed destination': mutated('--visibility', 'unknown'),
                'other source': mutated('--source-sha', '6' * 40),
            }.items():
                with self.subTest(case=label):
                    self.assertEqual(1, self.run_artifact_gate(*argv, pin=pin).returncode, label)
            for label, (artifacts, override_ref) in {
                'source SHA only': ({}, None),
                'incomplete entry': ({'oci': {k: v for k, v in entry.items() if k != 'sbom_sha256'}}, None),
                'missing registry in approval': ({'oci': {k: v for k, v in entry.items() if k != 'registry'}}, None),
                'missing repository in approval': ({'oci': {k: v for k, v in entry.items() if k != 'repository'}}, None),
                'disallowed registry even when approved': ({'oci': {**entry, 'registry': 'docker.io'}}, 'docker.io/axiomasoft/vaulter-hub'),
                'accepted public, run claims private': ({'oci': {**entry, 'visibility': 'public'}}, None),
            }.items():
                with self.subTest(case=label):
                    other, other_pin = self.approval_file(tmp, artifacts)
                    argv = (mutated('--image-ref', override_ref) if override_ref else list(base)) + ['--approval', str(other)]
                    self.assertEqual(1, self.run_artifact_gate(*argv, pin=other_pin).returncode, label)

    def test_resolve_qualification_run_enforces_exact_sha_repo_workflow_and_artifact(self):
        import contextlib, io, runpy, urllib.error, urllib.request, zipfile
        from unittest import mock
        resolver = runpy.run_path(str(ROOT / 'scripts/release/resolve-qualification-run.py'))
        handler = resolver['_CrossHostAuthStrippingRedirectHandler']()
        origin_req = urllib.request.Request(
            'https://api.github.com/repos/axiomasoft/vaulter/actions/artifacts/701/zip',
            headers={'Authorization': 'Bearer tok', 'X-GitHub-Api-Version': '2022-11-28', 'User-Agent': 'test'},
        )
        cross_req = handler.redirect_request(
            origin_req, io.BytesIO(), 302, 'Found', {},
            'https://pipelines.actions.githubusercontent.com/blob?sig=xyz',
        )
        self.assertIsNotNone(cross_req)
        for hdr_map in (cross_req.headers, cross_req.unredirected_hdrs):
            lower_keys = {k.lower() for k in hdr_map}
            self.assertNotIn('authorization', lower_keys)
            self.assertNotIn('x-github-api-version', lower_keys)
        with self.assertRaises(urllib.error.URLError):
            handler.redirect_request(origin_req, io.BytesIO(), 302, 'Found', {}, 'http://insecure.example/blob')
        repo = 'axiomasoft/vaulter'
        sha = self.SOURCE
        valid_run = {
            'id': 987654321,
            'head_sha': sha,
            'status': 'completed',
            'conclusion': 'success',
            'event': 'workflow_dispatch',
            'pull_requests': [],
            'repository': {'full_name': repo},
            'head_repository': {'full_name': repo},
            'path': '.github/workflows/weekly-full.yml',
        }
        approval_run = {
            **valid_run,
            'id': 987654320,
            'path': '.github/workflows/external-approval.yml',
        }

        def make_zip(files):
            buf = io.BytesIO()
            with zipfile.ZipFile(buf, 'w') as zf:
                for name, body in files.items():
                    zf.writestr(name, json.dumps(body) if isinstance(body, dict) else body)
            return buf.getvalue()

        qual_receipt = {
            'schema': 'vaulter.release-qualification/v1',
            'source_sha': sha,
            'ci_gate': {'sha': sha, 'conclusion': 'success'},
        }
        npm_line_receipt = {
            **qual_receipt,
            'release_line': 'npm-vue',
            'channel': 'public',
            'artifacts': {'@vaulter/vue': {'version': '1.0.0', 'tgz_sha256': 'a' * 64, 'integrity': 'sha512-AAAA'}},
        }
        oci_approval = {
            'status': 'approved',
            'source_sha': sha,
            'artifacts': {
                'npm': {'@vaulter/vue': {'kind': 'npm', 'version': '1.0.0'}},
                'oci': {'kind': 'oci', 'digest': 'sha256:' + 'b' * 64},
            },
        }
        weekly_zip = make_zip({
            'qualification.json': qual_receipt,
            'npm-vue.json': npm_line_receipt,
        })
        weekly_only_qual_zip = make_zip({'qualification.json': qual_receipt})
        approval_zip = make_zip({
            'qualification.json': qual_receipt,
            'npm-vue.json': npm_line_receipt,
            'npm-visibility.json': {'@vaulter/vue': 'public'},
            'artifact-approval.json': oci_approval,
        })
        artifacts_meta = {'artifacts': [{'id': 701, 'name': 'release-qualification', 'expired': False, 'size_in_bytes': len(weekly_zip), 'archive_download_url': 'https://api.github.com/repos/axiomasoft/vaulter/actions/artifacts/701/zip'}]}
        approval_meta = {'artifacts': [{'id': 702, 'name': 'release-qualification', 'expired': False, 'size_in_bytes': len(approval_zip), 'archive_download_url': 'https://api.github.com/repos/axiomasoft/vaulter/actions/artifacts/702/zip'}]}

        class FakeResp:
            def __init__(self, payload):
                self._data = payload if isinstance(payload, bytes) else json.dumps(payload).encode('utf-8')
            def __enter__(self):
                return self
            def __exit__(self, *exc):
                return False
            def read(self, n=-1):
                return self._data if n < 0 else self._data[:n]

        def mock_api(req, timeout=20):
            url = req.full_url
            if url.endswith('/actions/runs/987654321'):
                return FakeResp(valid_run)
            if url.endswith('/actions/runs/987654320'):
                return FakeResp(approval_run)
            if '/runs/987654321/artifacts' in url:
                return FakeResp(artifacts_meta)
            if '/runs/987654320/artifacts' in url:
                return FakeResp(approval_meta)
            if url.endswith('/artifacts/701/zip'):
                return FakeResp(weekly_zip)
            if url.endswith('/artifacts/702/zip'):
                return FakeResp(approval_zip)
            if f'head_sha={sha}' in url:
                return FakeResp({'workflow_runs': [valid_run, approval_run]})
            raise AssertionError(f'unexpected URL {url}')

        with tempfile.TemporaryDirectory() as tmp:
            gh_out = Path(tmp) / 'gh_out.txt'
            sink = io.StringIO()
            with mock.patch.dict('os.environ', {'GH_TOKEN': 'tok'}), mock.patch('urllib.request.OpenerDirector.open', side_effect=mock_api), contextlib.redirect_stdout(sink), contextlib.redirect_stderr(sink):
                self.assertEqual(0, resolver['main'](['--repo', repo, '--sha', sha, '--run-id', '987654321', '--require-line', 'npm-vue', '--github-output', str(gh_out)]))
                self.assertIn('run_id=987654321\n', gh_out.read_text())
                self.assertEqual(0, resolver['main'](['--repo', repo, '--sha', sha, '--require-line', 'npm-vue']))
                # --extra-workflow must append to (not replace) DEFAULT_ALLOWED_WORKFLOWS (weekly-full.yml),
                # so weekly-full run 987654321 remains trusted even when external-approval.yml is configured.
                self.assertEqual(
                    ('.github/workflows/weekly-full.yml', '.github/workflows/external-approval.yml'),
                    resolver['parse_allowed_workflows']([], '.github/workflows/external-approval.yml'),
                )
                gh_out_weekly_with_extra = Path(tmp) / 'gh_out_weekly_extra.txt'
                self.assertEqual(0, resolver['main'](['--repo', repo, '--sha', sha, '--extra-workflow', '.github/workflows/external-approval.yml', '--require-line', 'npm-vue', '--github-output', str(gh_out_weekly_with_extra)]))
                # Separate weekly receipt run (987654321) vs external approval run (987654320):
                # weekly-only approval lookup selects 987654320 even when weekly-full.yml has only npm-vue.json.
                gh_out2 = Path(tmp) / 'gh_out2.txt'
                self.assertEqual(0, resolver['main'](['--repo', repo, '--sha', sha, '--extra-workflow', '.github/workflows/external-approval.yml', '--require-any-file', 'qualification.json,oci.json', '--require-approval', 'oci', '--github-output', str(gh_out2)]))
                self.assertIn('run_id=987654320\n', gh_out2.read_text())
                # Explicitly passing weekly-full run 987654321 for OCI approval MUST refuse.
                with self.assertRaises(SystemExit) as ctx_unusable:
                    resolver['main'](['--repo', repo, '--sha', sha, '--run-id', '987654321', '--require-approval', 'oci'])
                self.assertEqual(1, ctx_unusable.exception.code)

        # Even with a valid weekly-full run, qualification.json alone must refuse when --require-line npm-vue or --require-approval is requested.
        def only_qual_api(req, timeout=20):
            url = req.full_url
            if url.endswith('/artifacts/701/zip'):
                return FakeResp(weekly_only_qual_zip)
            return mock_api(req, timeout=timeout)

        for req_args in (['--require-line', 'npm-vue'], ['--require-approval', 'oci'], ['--require-approval', 'npm', '--require-file', 'npm-visibility.json']):
            with self.subTest(incompatible_weekly_only=req_args):
                sink = io.StringIO()
                with mock.patch.dict('os.environ', {'GH_TOKEN': 'tok'}), mock.patch('urllib.request.OpenerDirector.open', side_effect=only_qual_api), contextlib.redirect_stdout(sink), contextlib.redirect_stderr(sink):
                    with self.assertRaises(SystemExit) as ctx:
                        resolver['main'](['--repo', repo, '--sha', sha, *req_args])
                    self.assertEqual(1, ctx.exception.code)

        for label, bad_run, bad_art in [
            ('wrong sha', {**valid_run, 'head_sha': '0' * 40}, artifacts_meta),
            ('failed run', {**valid_run, 'conclusion': 'failure'}, artifacts_meta),
            ('pull_request event', {**valid_run, 'event': 'pull_request'}, artifacts_meta),
            ('fork repo', {**valid_run, 'head_repository': {'full_name': 'attacker/vaulter'}}, artifacts_meta),
            ('untrusted workflow path', {**valid_run, 'path': '.github/workflows/ci.yml'}, artifacts_meta),
            ('expired artifact', valid_run, {'artifacts': [{'name': 'release-qualification', 'expired': True, 'size_in_bytes': 128}]}),
            ('missing artifact', valid_run, {'artifacts': []}),
        ]:
            with self.subTest(case=label):
                def bad_api(req, timeout=20):
                    url = req.full_url
                    if url.endswith('/artifacts') or '/artifacts?' in url:
                        return FakeResp(bad_art)
                    if url.endswith('/artifacts/701/zip'):
                        return FakeResp(weekly_zip)
                    if '/runs/' in url and 'head_sha=' not in url:
                        return FakeResp(bad_run)
                    return FakeResp({'workflow_runs': [bad_run]})
                sink = io.StringIO()
                with mock.patch.dict('os.environ', {'GH_TOKEN': 'tok'}), mock.patch('urllib.request.OpenerDirector.open', side_effect=bad_api), contextlib.redirect_stdout(sink), contextlib.redirect_stderr(sink):
                    with self.assertRaises(SystemExit) as ctx:
                        resolver['main'](['--repo', repo, '--sha', sha, '--run-id', '987654321'])
                    self.assertEqual(1, ctx.exception.code)
                    with self.assertRaises(SystemExit) as ctx_lookup:
                        resolver['main'](['--repo', repo, '--sha', sha])
                    self.assertEqual(1, ctx_lookup.exception.code)

    def test_artifact_gate_npm_private_needs_a_probed_private_destination_even_with_an_authenticated_approval(self):
        with tempfile.TemporaryDirectory() as tmp:
            tgz, sha, integrity = self.synthetic_tgz(tmp)
            private = {**self.npm_entry(sha, integrity), 'channel': 'private', 'visibility': 'private'}
            approval, pin = self.approval_file(tmp, {'npm': {'@vaulter/vue': private}})
            base = ('npm', '--tgz', str(tgz), '--approval', str(approval), '--source-sha', self.SOURCE)
            verified = Path(tmp) / 'verified.txt'
            ok = self.run_artifact_gate(*base, '--channel', 'private', '--visibility', 'private', '--emit-verified', str(verified), pin=pin)
            self.assertEqual(0, ok.returncode, ok.stderr)  # probed-private positive control (synthetic protocol only)
            self.assertEqual(f'{tgz}\trestricted\n', verified.read_text())
            for label, flags in {'public destination': ('--channel', 'private', '--visibility', 'public'),
                                 'unprobed destination': ('--channel', 'private', '--visibility', 'unknown'),
                                 'empty visibility': ('--channel', 'private', '--visibility', ''),
                                 'public channel claimed for a private approval': ('--channel', 'public', '--visibility', 'private')}.items():
                with self.subTest(case=label):
                    result = self.run_artifact_gate(*base, *flags, pin=pin)
                    self.assertEqual(1, result.returncode, result.stdout)
                    self.assertRegex(result.stderr, 'channel|private|visibility')
            for label, entry in {'approval accepted a public destination for a private channel': {**private, 'visibility': 'public'},
                                 'approval without channel': {k: v for k, v in private.items() if k != 'channel'},
                                 'approval without visibility': {k: v for k, v in private.items() if k != 'visibility'}}.items():
                with self.subTest(case=label):
                    other, other_pin = self.approval_file(tmp, {'npm': {'@vaulter/vue': entry}})
                    argv = ('npm', '--tgz', str(tgz), '--approval', str(other), '--source-sha', self.SOURCE, '--channel', 'private', '--visibility', 'private')
                    self.assertEqual(1, self.run_artifact_gate(*argv, pin=other_pin).returncode, label)
            # no channel/visibility at all is not a valid invocation, and a control character cannot reach the verified record
            self.assertNotEqual(0, __import__('subprocess').run(['python3', '-I', str(ROOT / 'scripts/release/artifact-gate.py'), *base], capture_output=True, env={**__import__('os').environ, 'VAULTER_ARTIFACT_APPROVAL_SHA256': pin}).returncode)
            approval, pin = self.approval_file(tmp, {'npm': {'@vaulter/vue': private}})
            odd = Path(tmp) / 'odd\nname.tgz'
            odd.write_bytes(tgz.read_bytes())
            result = self.run_artifact_gate('npm', '--tgz', str(odd), '--approval', str(approval), '--source-sha', self.SOURCE, '--channel', 'private', '--visibility', 'private', '--emit-verified', str(Path(tmp) / 'v2.txt'), pin=pin)
            self.assertEqual(1, result.returncode)
            self.assertIn('control characters', result.stderr)
