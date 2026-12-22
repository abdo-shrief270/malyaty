// The API sends no navigation entry for the module: the rates are a section of the settings.
export default defineNuxtPlugin(() => {
  correctCurrencyExponents()
  registerSettingsSections([
    { key: 'exchange-rates', group: 'workspace', label: 'currency.section', to: '/app/settings/exchange-rates', permission: 'multi_currency.view', order: 80 },
  ])
  registerStateReset(useExchangeRatesReset())
  // The list is the same in every workspace.
  const resetCurrencies = useCurrenciesReset()
  registerStateReset((change) => {
    if (change === 'user') resetCurrencies()
  })
})
