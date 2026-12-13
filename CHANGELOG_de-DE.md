# Changelog

# 1.0.1

- Kunden sehen auf der Bestellschaltfläche eine Ladeanzeige, bis sich das Zahlungsfenster öffnet.

# 1.0.0

- Erste öffentliche Version, für Shopware 6.7. Fügt die Zahlungsart Crypto payment hinzu: Kunden
  bezahlen mit Stablecoins und Kryptowährungen, jede Zahlung geht direkt an Ihre eigene Wallet.
- Jeder Verkaufskanal wird unter Einstellungen > Erweiterungen > TLY Pay verbunden: bei TLY Pay
  anmelden und freigeben, ohne Schlüssel von Hand zu kopieren.
- Im Checkout zeigt Crypto payment die Symbole der Kryptowährungen, die Sie auswählen, mit Vorschau
  und auf Wunsch mit ihren Namen. Kunden bezahlen in einem Fenster auf Ihrer Shopseite oder auf der
  gehosteten TLY Pay Seite und können eine unbezahlte Bestellung später in ihrem Kundenkonto bezahlen.
- Eine Bestellung gilt erst als bezahlt, wenn TLY Pay die vollständige Zahlung auf der Blockchain
  bestätigt. Eine Teilzahlung markiert sie als teilweise bezahlt, eine Überzahlung wird Ihnen zur
  Prüfung angezeigt.
- Wird eine Bestellung in Shopware storniert, wird ihre offene TLY Pay Zahlung ebenfalls storniert und
  kann nicht mehr bezahlt werden.
- Die TLY Pay Seite in der Shopware Administration listet alle Zahlungen mit Status und Verlauf. Mit
  Abgleichen prüfen Sie eine Bestellung erneut, verpasste Aktualisierungen werden automatisch
  nachgeholt.
- Die Seiten in der Administration sind auf Deutsch und Englisch verfügbar.
