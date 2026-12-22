// Browsers know how many decimals of a currency people use today (LBP 0, IQD 0), and the shell's formatMoney() asks
// them. The API counts in the minor units of ISO 4217 (LBP 2, IQD 3), so without this an amount in LBP would show a
// hundred times too large. GET /currencies says the same and wins once it is loaded; it is loaded only where somebody
// chooses a currency. tests/currencies.test.ts compares these with the API's list.
const exponents: Record<number, string> = {
  2: 'AFN ALL COP HUF IDR IRR KPW LAK LBP MGA MMK PKR SOS SYP YER',
  3: 'IQD',
}

export function correctCurrencyExponents(): void {
  for (const [exponent, codes] of Object.entries(exponents)) {
    for (const code of codes.split(' ')) setCurrencyExponent(code, Number(exponent))
  }
}
