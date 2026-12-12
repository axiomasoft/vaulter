import { inject, type InjectionKey } from 'vue'

/** The strings the built-in viewers render; hosts override any of them per locale. */
export type VaulterMessageKey =
  | 'document.viewing'
  | 'document.readonly'
  | 'document.dirty'
  | 'document.saving'
  | 'document.saved'
  | 'document.conflict'
  | 'document.refreshFailed'
  | 'document.loadFailed'
  | 'document.saveFailed'
  | 'document.sessionFailed'
  | 'document.downloadDraft'
  | 'document.noEditor'
  | 'viewer.unsupported.title'
  | 'viewer.unsupported.typeUnavailable'
  | 'viewer.unsupported.noViewer'
  | 'viewer.download'
  | 'viewer.loading'
  | 'viewer.previewFailed'
  | 'viewer.downloadNotAllowed'
  | 'name.empty'
  | 'name.path_alias'
  | 'name.separator'
  | 'name.control_char'
  | 'name.reserved_char'
  | 'name.trailing_dot_or_space'
  | 'name.leading_or_trailing_space'
  | 'name.reserved_name'
  | 'name.too_long'

export type VaulterMessages = Partial<Record<VaulterMessageKey, string>>

const DEFAULT_MESSAGES: Record<string, Record<VaulterMessageKey, string>> = {
  en: {
    'document.viewing': 'Viewing document',
    'document.readonly': 'Read only',
    'document.dirty': 'Edits in this tab',
    'document.saving': 'Waiting for confirmation',
    'document.saved': 'Saved',
    'document.conflict': 'Someone saved this document first. Your edits are still in this tab. Compare both versions before saving again.',
    'document.refreshFailed': 'The document changed. The new version could not be loaded. Your edits are still in this tab.',
    'document.loadFailed': 'Could not load this document.',
    'document.saveFailed': 'Save not confirmed. Keep this tab open and check the server version.',
    'document.sessionFailed': 'The editing session is unavailable. Read only.',
    'document.downloadDraft': 'Download my version',
    'document.noEditor': 'No editor is mounted for this document. Register a viewer for {key} or fill the editor slot.',
    'viewer.unsupported.title': 'This item cannot be opened here',
    'viewer.unsupported.typeUnavailable': 'The document type "{type}" is not available in this application.',
    'viewer.unsupported.noViewer': 'No viewer is registered for this item.',
    'viewer.download': 'Download',
    'viewer.loading': 'Loading…',
    'viewer.previewFailed': 'The preview could not be loaded.',
    'viewer.downloadNotAllowed': 'You can see this item but not its contents.',
    'name.empty': 'The name must not be empty.',
    'name.path_alias': 'The name must not be "." or "..".',
    'name.separator': 'The name must not contain path separators (/ or \\).',
    'name.control_char': 'The name must not contain control characters.',
    'name.reserved_char': 'The name must not contain < > : " | ? * or invalid characters.',
    'name.trailing_dot_or_space': 'The name must not end with a dot.',
    'name.leading_or_trailing_space': 'The name must not start or end with a space.',
    'name.reserved_name': 'This name is reserved by operating systems (CON, NUL, COM1, desktop.ini, …).',
    'name.too_long': 'The name must be at most 255 characters.',
  },
  ru: {
    'document.viewing': 'Просмотр документа',
    'document.readonly': 'Только чтение',
    'document.dirty': 'Правки в этой вкладке',
    'document.saving': 'Ждём подтверждения',
    'document.saved': 'Сохранено',
    'document.conflict': 'Другой автор сохранил документ раньше. Ваши правки остались в этой вкладке. Сравните обе версии перед повторным сохранением.',
    'document.refreshFailed': 'Документ изменился. Новую версию загрузить не удалось. Ваши правки остались в этой вкладке.',
    'document.loadFailed': 'Не удалось загрузить документ.',
    'document.saveFailed': 'Нет подтверждения сохранения. Оставьте вкладку открытой и проверьте версию на сервере.',
    'document.sessionFailed': 'Сеанс редактирования недоступен. Документ открыт для чтения.',
    'document.downloadDraft': 'Скачать мой вариант',
    'document.noEditor': 'Для документа нет редактора. Подключите просмотрщик для {key} или заполните слот редактора.',
    'viewer.unsupported.title': 'Этот элемент нельзя открыть здесь',
    'viewer.unsupported.typeUnavailable': 'Тип документа «{type}» недоступен в этом приложении.',
    'viewer.unsupported.noViewer': 'Для этого элемента не зарегистрирован просмотрщик.',
    'viewer.download': 'Скачать',
    'viewer.loading': 'Загрузка…',
    'viewer.previewFailed': 'Не удалось загрузить предпросмотр.',
    'viewer.downloadNotAllowed': 'Вы видите элемент, но не его содержимое.',
    'name.empty': 'Имя не должно быть пустым.',
    'name.path_alias': 'Имя не может быть «.» или «..».',
    'name.separator': 'Имя не должно содержать разделители пути (/ или \\).',
    'name.control_char': 'Имя не должно содержать управляющие символы.',
    'name.reserved_char': 'Имя не должно содержать < > : " | ? * и недопустимые символы.',
    'name.trailing_dot_or_space': 'Имя не должно оканчиваться точкой.',
    'name.leading_or_trailing_space': 'Имя не должно начинаться или заканчиваться пробелом.',
    'name.reserved_name': 'Это имя зарезервировано операционными системами (CON, NUL, COM1, desktop.ini, …).',
    'name.too_long': 'Имя должно быть не длиннее 255 символов.',
  },
}

export interface VaulterI18nOptions {
  /** `en` (default) and `ru` ship with the package; any other locale falls back to `en` per key. */
  locale?: string
  /** Host overrides, merged over the shipped messages of the same locale. */
  messages?: Record<string, VaulterMessages>
}

export interface VaulterI18n {
  locale: string
  t(key: VaulterMessageKey, params?: Record<string, string>): string
}

export const vaulterI18nKey: InjectionKey<VaulterI18n> = Symbol('vaulter.i18n')

export function createVaulterI18n(options: VaulterI18nOptions = {}): VaulterI18n {
  const locale = options.locale ?? 'en'

  return {
    locale,
    t(key, params = {}) {
      const template = options.messages?.[locale]?.[key]
        ?? DEFAULT_MESSAGES[locale]?.[key]
        ?? DEFAULT_MESSAGES.en[key]

      return template.replace(/\{(\w+)\}/g, (placeholder, name: string) => params[name] ?? placeholder)
    },
  }
}

const fallbackI18n = createVaulterI18n()

/** The i18n the plugin provided; the English defaults when the component runs without it. */
export function useVaulterI18n(): VaulterI18n {
  return inject(vaulterI18nKey, fallbackI18n)
}
