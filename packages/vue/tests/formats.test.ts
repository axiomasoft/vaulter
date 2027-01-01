import { describe, expect, it } from 'vitest'
import { createVaulterI18n } from '../src/i18n'

describe('Format translations', () => {
  it('provides en and ru i18n keys for format menus and choices', () => {
    const en = createVaulterI18n({ locale: 'en' })
    const ru = createVaulterI18n({ locale: 'ru' })

    expect(en.t('format.menu.new')).toBe('New')
    expect(en.t('format.menu.openWith')).toBe('Open with')
    expect(ru.t('format.menu.new')).toBe('Создать')
    expect(ru.t('format.menu.openWith')).toBe('Открыть с помощью')
    expect(ru.t('format.choice.downloadSafe')).toBe('Безопасно скачать')
  })
})
