export interface ModuleDependency {
  id: string
  optional?: boolean
}

export interface ModuleManifest {
  id: string
  version: string
  hostProtocolMajor: number
  dependencies: ModuleDependency[]
  handlers: string[]
  capabilities: string[]
  title?: string
}

export interface HostInstanceConfig {
  instanceId: string
  locale?: string
  theme?: string
  abilities?: string[]
  enabledModules?: string[]
  options?: Record<string, unknown>
}

export interface ManifestValidationError {
  code: string
  path: string
  message: string
}

export interface ManifestValidationResult {
  valid: boolean
  errors: ManifestValidationError[]
}

export const FORBIDDEN_CODE_KEYS: ReadonlySet<string> = new Set([
  'script',
  'code',
  'eval',
  'moduleUrl',
  'remoteEntry',
  'cdnUrl',
  'importUrl',
  'loaderUrl',
  'function',
  'html',
])

export const FORBIDDEN_GLOBAL_CONFIG_KEYS: ReadonlySet<string> = new Set([
  'globalTenantConfig',
  'deviceOverrides',
])

const MODULE_ID_RE = /^[a-z0-9][a-z0-9._/-]*$/
const SEMVER_RE = /^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/
const FORBIDDEN_URL_RE = /^\s*(?:https?:|data:|javascript:|blob:|vbscript:)/i

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

function scanForbiddenValues(
  value: unknown,
  path: string,
  errors: ManifestValidationError[],
  forbiddenKeys: ReadonlySet<string>,
): void {
  if (typeof value === 'string') {
    if (FORBIDDEN_URL_RE.test(value)) {
      errors.push({
        code: 'forbidden_code_url',
        path,
        message: `Executable or remote URL value is forbidden at "${path}"`,
      })
    }
    return
  }
  if (Array.isArray(value)) {
    value.forEach((item, index) => scanForbiddenValues(item, `${path}[${index}]`, errors, forbiddenKeys))
    return
  }
  if (isRecord(value)) {
    for (const [key, entry] of Object.entries(value)) {
      const nextPath = path ? `${path}.${key}` : key
      if (forbiddenKeys.has(key)) {
        errors.push({
          code: 'forbidden_key',
          path: nextPath,
          message: `Forbidden key "${key}" is not allowed`,
        })
        continue
      }
      scanForbiddenValues(entry, nextPath, errors, forbiddenKeys)
    }
  }
}

const ALLOWED_MANIFEST_KEYS: ReadonlySet<string> = new Set([
  'id',
  'version',
  'hostProtocolMajor',
  'dependencies',
  'handlers',
  'capabilities',
  'title',
])

export function validateModuleManifest(value: unknown): ManifestValidationResult {
  const errors: ManifestValidationError[] = []
  if (!isRecord(value)) {
    return {
      valid: false,
      errors: [{ code: 'invalid_manifest', path: '', message: 'Manifest must be an object' }],
    }
  }

  for (const key of Object.keys(value)) {
    if (FORBIDDEN_CODE_KEYS.has(key)) {
      errors.push({
        code: 'forbidden_key',
        path: key,
        message: `Forbidden executable or code-loading key "${key}"`,
      })
    } else if (!ALLOWED_MANIFEST_KEYS.has(key)) {
      errors.push({
        code: 'unknown_key',
        path: key,
        message: `Unknown manifest property "${key}"`,
      })
    }
  }

  if (typeof value.id !== 'string' || !MODULE_ID_RE.test(value.id)) {
    errors.push({ code: 'invalid_id', path: 'id', message: 'Manifest id must be a valid module identifier' })
  }

  if (typeof value.version !== 'string' || !SEMVER_RE.test(value.version)) {
    errors.push({ code: 'invalid_version', path: 'version', message: 'Manifest version must be valid semver' })
  }

  if (
    typeof value.hostProtocolMajor !== 'number'
    || !Number.isInteger(value.hostProtocolMajor)
    || value.hostProtocolMajor < 1
  ) {
    errors.push({
      code: 'invalid_host_protocol_major',
      path: 'hostProtocolMajor',
      message: 'hostProtocolMajor must be an integer >= 1',
    })
  }

  if (!Array.isArray(value.dependencies)) {
    errors.push({ code: 'invalid_dependencies', path: 'dependencies', message: 'dependencies must be an array' })
  } else {
    value.dependencies.forEach((dep, idx) => {
      const p = `dependencies[${idx}]`
      if (!isRecord(dep)) {
        errors.push({ code: 'invalid_dependency', path: p, message: 'Dependency entry must be an object' })
        return
      }
      if (typeof dep.id !== 'string' || !MODULE_ID_RE.test(dep.id)) {
        errors.push({ code: 'invalid_dependency_id', path: `${p}.id`, message: 'Dependency id must be valid' })
      }
      if (dep.optional !== undefined && typeof dep.optional !== 'boolean') {
        errors.push({
          code: 'invalid_dependency_optional',
          path: `${p}.optional`,
          message: 'Dependency optional flag must be a boolean',
        })
      }
      for (const k of Object.keys(dep)) {
        if (k !== 'id' && k !== 'optional') {
          errors.push({ code: 'unknown_key', path: `${p}.${k}`, message: `Unknown dependency key "${k}"` })
        }
      }
    })
  }

  for (const field of ['handlers', 'capabilities'] as const) {
    const arr = value[field]
    if (!Array.isArray(arr) || !arr.every((item) => typeof item === 'string' && item.length > 0)) {
      errors.push({ code: `invalid_${field}`, path: field, message: `${field} must be an array of non-empty strings` })
    }
  }

  if (value.title !== undefined && (typeof value.title !== 'string' || value.title.length === 0)) {
    errors.push({ code: 'invalid_title', path: 'title', message: 'title must be a non-empty string' })
  }

  scanForbiddenValues(value, '', errors, FORBIDDEN_CODE_KEYS)

  return { valid: errors.length === 0, errors }
}

const ALLOWED_CONFIG_KEYS: ReadonlySet<string> = new Set([
  'instanceId',
  'locale',
  'theme',
  'abilities',
  'enabledModules',
  'options',
])

export function validateHostConfig(value: unknown): ManifestValidationResult {
  const errors: ManifestValidationError[] = []
  if (!isRecord(value)) {
    return {
      valid: false,
      errors: [{ code: 'invalid_config', path: '', message: 'Config must be an object' }],
    }
  }

  for (const key of Object.keys(value)) {
    if (FORBIDDEN_CODE_KEYS.has(key) || FORBIDDEN_GLOBAL_CONFIG_KEYS.has(key)) {
      errors.push({
        code: 'forbidden_key',
        path: key,
        message: `Forbidden config key "${key}"`,
      })
    } else if (!ALLOWED_CONFIG_KEYS.has(key)) {
      errors.push({
        code: 'unknown_key',
        path: key,
        message: `Unknown config property "${key}"`,
      })
    }
  }

  if (typeof value.instanceId !== 'string' || value.instanceId.length === 0) {
    errors.push({ code: 'invalid_instance_id', path: 'instanceId', message: 'instanceId must be a non-empty string' })
  }

  for (const strField of ['locale', 'theme'] as const) {
    if (value[strField] !== undefined && (typeof value[strField] !== 'string' || value[strField].length === 0)) {
      errors.push({ code: `invalid_${strField}`, path: strField, message: `${strField} must be a non-empty string` })
    }
  }

  for (const arrField of ['abilities', 'enabledModules'] as const) {
    const arr = value[arrField]
    if (arr !== undefined && (!Array.isArray(arr) || !arr.every((item) => typeof item === 'string' && item.length > 0))) {
      errors.push({ code: `invalid_${arrField}`, path: arrField, message: `${arrField} must be an array of non-empty strings` })
    }
  }

  if (value.options !== undefined && !isRecord(value.options)) {
    errors.push({ code: 'invalid_options', path: 'options', message: 'options must be an object' })
  }

  const forbidden = new Set([...FORBIDDEN_CODE_KEYS, ...FORBIDDEN_GLOBAL_CONFIG_KEYS])
  scanForbiddenValues(value, '', errors, forbidden)

  return { valid: errors.length === 0, errors }
}
