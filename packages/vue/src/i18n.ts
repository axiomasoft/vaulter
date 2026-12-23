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
  | 'name.title'
  | 'name.label'
  | 'name.placeholder'
  | 'name.save'
  | 'name.create'
  | 'name.cancel'
  | 'name.close'
  | 'breadcrumb.label'
  | 'breadcrumb.root'
  | 'breadcrumb.showHidden'
  | 'list.label'
  | 'action.rename'
  | 'action.move'
  | 'action.copy'
  | 'action.trash'
  | 'action.restore'
  | 'action.purge'
  | 'action.download'
  | 'action.share'
  | 'drive.newFolder'
  | 'drive.upload'
  | 'drive.viewMode'
  | 'drive.viewList'
  | 'drive.viewGrid'
  | 'drive.searchPlaceholder'
  | 'drive.searchLabel'
  | 'drive.clearSearch'
  | 'drive.searchResults'
  | 'drive.noMatches'
  | 'drive.empty'
  | 'drive.loadMore'
  | 'drive.confirmTrash'
  | 'drive.confirmPurge'
  | 'drive.conflict'
  | 'drive.genericError'
  | 'format.menu.new'
  | 'format.menu.openWith'
  | 'format.menu.import'
  | 'format.choice.required'
  | 'format.choice.ambiguous'
  | 'format.choice.signatureMismatch'
  | 'format.choice.unsupportedVersion'
  | 'format.choice.downloadSafe'
  | 'conflict.title'
  | 'conflict.unresolved'
  | 'conflict.base'
  | 'conflict.local'
  | 'conflict.remote'
  | 'conflict.showBase'
  | 'conflict.hideBase'
  | 'conflict.prev'
  | 'conflict.next'
  | 'conflict.choice.local'
  | 'conflict.choice.remote'
  | 'conflict.choice.manual'
  | 'conflict.manualInput'
  | 'conflict.hintReused'
  | 'conflict.staleRemote'
  | 'conflict.checking'
  | 'conflict.checkStatus'
  | 'conflict.revoked'
  | 'conflict.defer'
  | 'conflict.saveCopy'
  | 'conflict.apply'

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
    'name.title': 'Name',
    'name.label': 'Name',
    'name.placeholder': 'Name',
    'name.save': 'Save',
    'name.create': 'Create',
    'name.cancel': 'Cancel',
    'name.close': 'Close',
    'breadcrumb.label': 'Breadcrumb',
    'breadcrumb.root': 'Drive',
    'breadcrumb.showHidden': 'Show hidden folders',
    'list.label': 'Files',
    'action.rename': 'rename',
    'action.move': 'move',
    'action.copy': 'copy',
    'action.trash': 'trash',
    'action.restore': 'restore',
    'action.purge': 'purge',
    'action.download': 'download',
    'action.share': 'share',
    'drive.newFolder': 'New folder',
    'drive.upload': 'Upload',
    'drive.viewMode': 'View mode',
    'drive.viewList': 'List',
    'drive.viewGrid': 'Grid',
    'drive.searchPlaceholder': 'Search…',
    'drive.searchLabel': 'Search files',
    'drive.clearSearch': 'Clear search',
    'drive.searchResults': 'Results for “{query}”: {count}',
    'drive.noMatches': 'No matches.',
    'drive.empty': 'This folder is empty.',
    'drive.loadMore': 'Load more',
    'drive.confirmTrash': 'Move "{name}" to trash?',
    'drive.confirmPurge': 'Permanently delete "{name}"? This cannot be undone.',
    'drive.conflict': 'This item was changed by someone else. It has been reloaded — review it and try again.',
    'drive.genericError': 'Something went wrong.',
    'format.menu.new': 'New',
    'format.menu.openWith': 'Open with',
    'format.menu.import': 'Import',
    'format.choice.required': 'Choose how to open this file.',
    'format.choice.ambiguous': 'Multiple formats matched this file. Select one explicitly.',
    'format.choice.signatureMismatch': 'The file signature does not match the registered format.',
    'format.choice.unsupportedVersion': 'This format version is not supported by the current application.',
    'format.choice.downloadSafe': 'Download safely',
    'conflict.title': 'Resolve conflicts',
    'conflict.unresolved': 'Unresolved: {count}',
    'conflict.base': 'Base (B)',
    'conflict.local': 'Local (L)',
    'conflict.remote': 'Server (R)',
    'conflict.showBase': 'Show base',
    'conflict.hideBase': 'Hide base',
    'conflict.prev': 'Previous',
    'conflict.next': 'Next',
    'conflict.choice.local': 'Keep local',
    'conflict.choice.remote': 'Keep server',
    'conflict.choice.manual': 'Manual value',
    'conflict.manualInput': 'Manual value',
    'conflict.hintReused': 'Previous choice suggested because inputs match. Please confirm.',
    'conflict.staleRemote': 'Server version changed. Your local copy is kept separately.',
    'conflict.checking': 'Checking save status.',
    'conflict.checkStatus': 'Check status',
    'conflict.revoked': 'Access revoked. Both versions were cleared.',
    'conflict.defer': 'Decide later',
    'conflict.saveCopy': 'Save copy',
    'conflict.apply': 'Apply resolution',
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
    'name.title': 'Название',
    'name.label': 'Название',
    'name.placeholder': 'Название',
    'name.save': 'Сохранить',
    'name.create': 'Создать',
    'name.cancel': 'Отмена',
    'name.close': 'Закрыть',
    'breadcrumb.label': 'Путь',
    'breadcrumb.root': 'Диск',
    'breadcrumb.showHidden': 'Показать скрытые папки',
    'list.label': 'Файлы',
    'action.rename': 'Переименовать',
    'action.move': 'Переместить',
    'action.copy': 'Копировать',
    'action.trash': 'В корзину',
    'action.restore': 'Восстановить',
    'action.purge': 'Удалить навсегда',
    'action.download': 'Скачать',
    'action.share': 'Поделиться',
    'drive.newFolder': 'Новая папка',
    'drive.upload': 'Загрузить',
    'drive.viewMode': 'Вид списка',
    'drive.viewList': 'Список',
    'drive.viewGrid': 'Плитка',
    'drive.searchPlaceholder': 'Поиск…',
    'drive.searchLabel': 'Поиск файлов',
    'drive.clearSearch': 'Сбросить поиск',
    'drive.searchResults': 'Результаты по запросу «{query}»: {count}',
    'drive.noMatches': 'Ничего не найдено.',
    'drive.empty': 'Эта папка пуста.',
    'drive.loadMore': 'Загрузить ещё',
    'drive.confirmTrash': 'Переместить «{name}» в корзину?',
    'drive.confirmPurge': 'Удалить «{name}» навсегда? Это действие нельзя отменить.',
    'drive.conflict': 'Элемент был изменён другим пользователем. Он перезагружен — проверьте изменения и повторите попытку.',
    'drive.genericError': 'Что-то пошло не так.',
    'format.menu.new': 'Создать',
    'format.menu.openWith': 'Открыть с помощью',
    'format.menu.import': 'Импорт',
    'format.choice.required': 'Выберите, как открыть этот файл.',
    'format.choice.ambiguous': 'Несколько форматов совпали с этим файлом. Выберите один явно.',
    'format.choice.signatureMismatch': 'Сигнатура файла не совпадает с зарегистрированным форматом.',
    'format.choice.unsupportedVersion': 'Эта версия формата не поддерживается текущим приложением.',
    'format.choice.downloadSafe': 'Безопасно скачать',
    'conflict.title': 'Разрешение конфликтов',
    'conflict.unresolved': 'Нерешённых вопросов: {count}',
    'conflict.base': 'Исходная (B)',
    'conflict.local': 'На устройстве (L)',
    'conflict.remote': 'На сервере (R)',
    'conflict.showBase': 'Показать исходную',
    'conflict.hideBase': 'Скрыть исходную',
    'conflict.prev': 'Предыдущий',
    'conflict.next': 'Следующий',
    'conflict.choice.local': 'Оставить свою версию',
    'conflict.choice.remote': 'Взять версию сервера',
    'conflict.choice.manual': 'Ввести вручную',
    'conflict.manualInput': 'Значение вручную',
    'conflict.hintReused': 'Подсказка сохранена, так как входы совпали. Подтвердите выбор.',
    'conflict.staleRemote': 'Версия на сервере изменилась. Ваша копия сохранена отдельно.',
    'conflict.checking': 'Проверяем сохранение.',
    'conflict.checkStatus': 'Проверить статус',
    'conflict.revoked': 'Доступ отозван. Обе версии скрыты и очищены.',
    'conflict.defer': 'Решить позже',
    'conflict.saveCopy': 'Сохранить копию',
    'conflict.apply': 'Применить решение',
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
