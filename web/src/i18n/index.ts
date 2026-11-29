import i18n from 'i18next'
import { initReactI18next } from 'react-i18next'
import ar from './ar'
import en from './en'
import { courseAr, courseEn } from './course'
import { accessAr, accessEn } from './access'
import { assessAr, assessEn } from './assess'
import { careerAr, careerEn } from './career'
import { commAr, commEn } from './comm'
import { contentAr, contentEn } from './content'
import { evalAr, evalEn } from './evalc'
import { idnAr, idnEn } from './idn'
import { passAr, passEn } from './passing'
import { reportsAr, reportsEn } from './reports'
import { aiAr, aiEn } from './ai'
import { payAr, payEn } from './pay'
import { cmpAr, cmpEn } from './campus'
import { apaAr, apaEn } from './appearance'
import { hlpAr, hlpEn } from './help'
import { prvAr, prvEn } from './privacy'
import { socAr, socEn } from './social'
import { structureAr, structureEn } from './structure'
import { panelAr, panelEn } from './programPanel'
import { opsAr, opsEn } from './ops'
import { kitsAr, kitsEn } from './kits'
import { mgmtAr, mgmtEn } from './management'
import { studioAr, studioEn } from './studio'
import { surveysAr, surveysEn } from './surveys'
import { plcAr, plcEn } from './plc'
import { saberAr, saberEn } from './saber'
import { ssAr, ssEn } from './studio2'
import { ltiAr, ltiEn } from './lti'
import { m365Ar, m365En } from './m365'
import { minAr, minEn } from './ministry'
import { dutiesAr, dutiesEn } from './duties'
import { teachAr, teachEn } from './teaching'
import { tourAr, tourEn } from './tour'
import { trnAr, trnEn } from './trainees'
import { datasetAr, datasetEn } from './dataset'
import { liveTAr, liveTEn } from './liveTraining'
import { progDayAr, progDayEn } from './programDays'
import { charterAr, charterEn } from './roleCharter'

export type Locale = 'ar' | 'en'

const stored = (() => {
  try {
    return localStorage.getItem('tedc.locale') as Locale | null
  } catch {
    return null
  }
})()

// Arabic is the primary language of the platform.
export const initialLocale: Locale = stored === 'en' ? 'en' : 'ar'

export function applyDocumentLocale(locale: Locale) {
  document.documentElement.lang = locale
  document.documentElement.dir = locale === 'ar' ? 'rtl' : 'ltr'
}

i18n.use(initReactI18next).init({
  resources: { ar: { translation: { ...ar, surveys: surveysAr, plc: plcAr, saber: saberAr, ss: ssAr, mgmt: mgmtAr, kits: kitsAr, studio: studioAr, course: courseAr, learn: courseAr.learn, ...opsAr, ...accessAr, ...structureAr, ...assessAr, ...passAr, ...evalAr, ...careerAr, ...contentAr, ...commAr, ...reportsAr, ...idnAr, ...socAr, ...aiAr, ...payAr, ...prvAr, ...hlpAr, ...apaAr, ...cmpAr, ...ltiAr, ...m365Ar, ...minAr, ...teachAr, ...dutiesAr, ...tourAr, ...trnAr, ...datasetAr, ...liveTAr, ...progDayAr, ...charterAr, ...panelAr } }, en: { translation: { ...en, surveys: surveysEn, plc: plcEn, saber: saberEn, ss: ssEn, mgmt: mgmtEn, kits: kitsEn, studio: studioEn, course: courseEn, learn: courseEn.learn, ...opsEn, ...accessEn, ...structureEn, ...assessEn, ...passEn, ...evalEn, ...careerEn, ...contentEn, ...commEn, ...reportsEn, ...idnEn, ...socEn, ...aiEn, ...payEn, ...prvEn, ...hlpEn, ...apaEn, ...cmpEn, ...ltiEn, ...m365En, ...minEn, ...teachEn, ...dutiesEn, ...tourEn, ...trnEn, ...datasetEn, ...liveTEn, ...progDayEn, ...charterEn, ...panelEn } } },
  lng: initialLocale,
  fallbackLng: 'ar',
  interpolation: { escapeValue: false },
  returnObjects: true,
})

applyDocumentLocale(initialLocale)

i18n.on('languageChanged', (lng) => {
  applyDocumentLocale(lng as Locale)
  try {
    localStorage.setItem('tedc.locale', lng)
  } catch {
    /* storage unavailable */
  }
})

export default i18n
