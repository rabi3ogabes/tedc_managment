/**
 * Reading a name the way it is typed in a search: «المتدرّب التجريبي الأول» and «المتدرب التجريبي الاول» are the same
 * words. The marks are dropped, the forms of the alef, the yaa, the taa marbuta and the hamza seats are read as one
 * letter, and Latin letters lose their case. The server reads names the same way (`App\Support\ArabicSearch`).
 */
const MARKS = /[ً-ٰٕـ]/g
const LETTERS: Record<string, string> = { 'أ': 'ا', 'إ': 'ا', 'آ': 'ا', 'ٱ': 'ا', 'ى': 'ي', 'ی': 'ي', 'ئ': 'ي', 'ؤ': 'و', 'ة': 'ه', 'ک': 'ك' }
const DIGITS = '٠١٢٣٤٥٦٧٨٩'

export function foldArabic(text: string): string {
  return text.replace(MARKS, '').replace(/[أإآٱىیئؤةک]/g, (c) => LETTERS[c]).replace(/[٠-٩]/g, (d) => String(DIGITS.indexOf(d))).replace(/\s+/g, ' ').trim().toLowerCase()
}

/** Whether every word of the search is somewhere in the text, in any order. An empty search matches everything. */
export function matchesArabic(text: string, search: string): boolean {
  const hay = foldArabic(text)
  return foldArabic(search).split(' ').filter(Boolean).every((word) => hay.includes(word))
}
