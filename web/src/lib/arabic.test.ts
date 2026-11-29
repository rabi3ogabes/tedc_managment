import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { foldArabic, matchesArabic } from './arabic.ts'

describe('reading a name the way it is typed', () => {
  it('reads a name with its marks and hamza as the name typed without them', () => {
    assert.equal(foldArabic('المتدرّب  التجريبي الأول'), foldArabic('المتدرب التجريبي الاول'))
    assert.equal(foldArabic('مُنَى عليّ'), foldArabic('منى علي'))
    assert.equal(foldArabic('مدرسة الإسراء'), foldArabic('مدرسه الاسراء'))
    assert.equal(foldArabic(' KIT-٢٦ '), 'kit-26')
  })

  it('finds every word of the search, in any order', () => {
    assert.ok(matchesArabic('حقيبة إدارة الصف الفعّال KIT-26-001', 'الفعال ادارة'))
    assert.ok(matchesArabic('حقيبة إدارة الصف الفعّال KIT-26-001', 'kit-26'))
    assert.ok(!matchesArabic('حقيبة إدارة الصف الفعّال', 'القيادة'))
    assert.ok(matchesArabic('أي عنوان', '  '))
  })
})
