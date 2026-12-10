// Mirrors Contracts::balanceDueClause() so the contract preview reads the same
// as the PDF.

export const DEFAULT_BALANCE_DUE_DAYS = 10;

const ONES = [
  'zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine',
  'ten', 'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen',
  'seventeen', 'eighteen', 'nineteen',
];
const TENS = ['', '', 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'];

// Spells out 0–999 the way PHP's NumberFormatter SPELLOUT does ("twenty-one",
// "one hundred five").
export function numberToWords(n) {
  if (n < 20) return ONES[n];
  if (n < 100) {
    const rest = n % 10;
    return TENS[Math.floor(n / 10)] + (rest ? `-${ONES[rest]}` : '');
  }
  const rest = n % 100;
  return `${ONES[Math.floor(n / 100)]} hundred${rest ? ` ${numberToWords(rest)}` : ''}`;
}

export function balanceDueDays(value) {
  const days = value === null || value === undefined || value === '' ? NaN : Number(value);
  return Number.isInteger(days) && days >= 0 ? days : DEFAULT_BALANCE_DUE_DAYS;
}

export function balanceDueClause(value) {
  const days = balanceDueDays(value);
  if (days === 0) return 'on the day of the Performance';
  const words = days < 1000 ? numberToWords(days) : String(days);
  return `at least ${words} (${days}) ${days === 1 ? 'day' : 'days'} before the Performance`;
}
