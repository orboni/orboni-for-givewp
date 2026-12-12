=== Orboni for GiveWP ===
Contributors: orboni
Tags: crypto, cryptocurrency, donations, usdt, bitcoin
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.7
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Take donations in USDT, USDC, BTC, ETH and other coins, paid straight to your own wallets. Non-custodial: Orboni never holds your money.

== Description ==

Orboni adds "Crypto" to your GiveWP donation forms. The donor presses Donate, picks a coin on Orboni's payment page and pays from any wallet or exchange. The money goes straight to the wallet addresses you set in your Orboni dashboard; Orboni never receives, holds or forwards it. When the payment is final on the chain, the donation is completed by itself and GiveWP sends its receipt.

**What donors can give with**

* **USDT** on TRON, Ethereum, BNB Chain, Solana, TON, Polygon, Arbitrum, Optimism and Avalanche
* **USDC** on Ethereum, Base, Solana, Polygon, Arbitrum, Optimism, Avalanche, BNB Chain and Stellar
* **DAI** and **PYUSD**
* **BTC**, **ETH**, **BNB**, **SOL**, **TRX**, **POL**, **AVAX**, **LTC**, **DOGE**, **BCH**, **XRP**, **XLM** and TON's **GRAM**

The payment page offers only the coins you have set a wallet for in the Orboni dashboard.

**How it works**

* The donor picks "Crypto" on the form and is sent to Orboni's payment page, in their language, with the donation's amount in your site's currency.
* The page shows the exact amount in the chosen coin, an address and a QR code, and follows the transfer on the chain.
* Orboni tells your site with a signed webhook, and the donation moves on: Processing while the payment confirms, then Complete once it is final.
* Without a webhook the plugin still reads the payment back when the donor returns to your site, and checks again by itself: a few minutes later, up to a day after the payment page expires (Orboni still takes a payment that arrives that late), and for two weeks while a payment is on its way or held for your review.
* A donor who presses "Cancel and go back" on the payment page is back on your form, the page is closed and the donation cancelled. If the donor had chosen a coin on it, the page stays open and the donation waits for that payment, since it may have been sent from an exchange; a note says so. Orboni's payment page chooses the coin by itself when it offers a single coin on a single network, so then Cancel leaves the page open and the donation waiting. A donor who comes back before paying is sent to the same payment page again, while it asks the donation's amount.

**Built for real donations**

* Underpaid payments, and payments held for your review, leave the donation in Processing with a note. If that money, a payment on its way, or one short of an amount raised since, then leaves the chain or is never confirmed, the donation is Pending again, or Abandoned once its page has run out, and you get an email. A page that runs out after the donor chose a coin on it leaves the donation Pending until an hour after its end, with a note, since a payment sent from an exchange can take that long to be seen. A donation whose payment leaves the chain is Revoked and taken off GiveWP's totals until it is paid again. An overpaid donation is completed, and its note says how much arrived.
* GiveWP's test mode uses your Orboni test key: try the whole flow, simulate a payment, and switch test mode off to take real donations.
* A donation you cancel, put in the trash or delete has its payment page closed at Orboni while it could still be paid, so money sent to it later is held for your review instead of completing the donation. A page with a payment already on its way is left open, and a note asks you to check it in the Orboni dashboard. When a donation is cancelled by anything but someone who manages your donations (another plugin's scheduled task, say), a page where the donor has chosen a coin stays open, with a note, and is closed an hour after its end unless money is on its way on it.
* A donation paid through Orboni and then set back to another status gets a note and an email: saved from GiveWP's classic donation screen opened before the payment, asking you to set it back; changed on its screen otherwise, saying so; by another change, asking you to check it. GiveWP's weekly clean-up of week-old pending donations never abandons such a donation.
* Money on its way, held for your review or part paid for a donation you have already completed by hand, refunded or put in the trash is noted on the donation, which is left as it is; money held, or part paid that will not complete it, also emails you, and so does that money leaving the chain or never being confirmed. A payment in full on a donation already completed another way, refunded or in the trash leaves it as it is, with a note and an email. More money after a donation was paid gets a note and an email too. Part of a payment on the page of a donation you completed by hand is said as such: the page asks for the rest, and a payment in full there is recorded as the donation's payment.
* Works with the visual form builder's forms and with GiveWP's option-based forms.

Your site can take donations in US dollars, euros, pounds, Swiss francs, złoty, Czech koruna, forints, lei, Danish, Swedish and Norwegian kroner, Icelandic krónur, lira, yen, won, yuan, Hong Kong and Singapore dollars, rupees, rupiah, ringgit, pesos (Philippine and Mexican), baht, shekels, Australian, New Zealand and Canadian dollars, reais, rand, hryvnias, Argentine and Chilean pesos, dirhams, riyals, Taiwan dollars and đồng. Orboni turns the amount into dollars at the rate of the day (the European Central Bank's, or the market's for a currency the ECB does not publish), and the donor pays that in the coin they pick. A payment is worth at least $1.

One-time donations only: a coin cannot be charged again by itself, so GiveWP takes recurring donations with your other gateways.

== Installation ==

1. Install and activate the plugin (GiveWP 3.0 or later must be active).
2. Sign up at [orboni.com](https://orboni.com), add a project and set the wallet addresses you want to be paid to.
3. In the Orboni dashboard, under Developers → API keys, copy the test secret key (`sk_test_…`) and the live one (`sk_live_…`).
4. In WordPress, go to Donations → Settings → Payment Gateways → Orboni and paste them. Then tick "Orboni (crypto)" under Donations → Settings → Payment Gateways → Gateways, for the visual builder's forms and the option-based ones.
5. In the Orboni dashboard, under Developers → Webhooks, add an endpoint with the address shown on the plugin's settings (`https://your-site.example/wp-json/orboni-givewp/v1/webhook`), once in test mode and once live, and paste each signing secret (`whsec_…`) into its field.
6. With GiveWP's test mode on, give a test donation. Once it works, switch test mode off.

== Frequently Asked Questions ==

= Does Orboni hold the money? =

No. Donors pay to the wallet addresses you set in your dashboard, and the money is yours from the moment it is on the chain. Orboni watches the chain and tells your site; it never has your keys or your coins.

= My site is not in US dollars. =

Orboni takes 37 currencies, listed above: the payment page shows the donation in your site's currency, and the donor pays its worth at the rate of the day. With a currency outside the list crypto is not offered on your forms, and the settings page says so.

= What happens if a donor sends too little or too much? =

Too little: the payment page asks for the rest, and the donation waits in Processing with a note. If the page expires part paid, change the donation's amount to what arrived and complete it, or send the money back. Too much: the donation is completed, and a note says how much arrived in all. Only a payment far above the amount (over twice it, and over $50 more) to a Bitcoin-style address is held for your review in the Orboni dashboard first, since it may be someone else's payment; the donation waits in Processing until you accept it there.

= Can donors give every month? =

Not with crypto: a coin payment is made by the donor each time, so GiveWP takes recurring donations with your other gateways.

= How do refunds work? =

The money is in your wallet, so you send a refund from there, then mark the donation Refunded in GiveWP and record the refund in the Orboni dashboard.

= Where are the logs? =

Turn on "Debug log" in the plugin's settings, then look under Donations → Tools → Logs for the source "orboni". Errors are logged even with it off. Keys and signing secrets are never logged.

= Can I use one Orboni project for several sites? =

Yes. Each site adds its own webhook endpoint, and each one acts only on its own donations.

== External services ==

This plugin connects to Orboni (https://orboni.com), the payment service it exists for. Without it the plugin does nothing.

* **When a donor presses Donate with "Crypto"**, the plugin sends Orboni the donation's amount and currency, the form's title, the donation's number, your site's name, the donor's email address, the donor's language, the addresses to return the donor to, the donation's and the form's ids and a short hash of your site's address (to tell your sites apart). Orboni uses them to draw the payment page and to send the donor a receipt.
* **When the donor returns or cancels, when a webhook arrives, and in scheduled checks: after the payment page is opened and for a day after it expires, for two weeks while a payment is on its way or held for review, for two days after a payment, and again after one that could not be done**, the plugin asks Orboni for the payment's status by its session id; when the donor cancels with nothing paid and no coin chosen, it asks Orboni to close the page. **When a donation is cancelled, put in the trash or deleted**, the plugin reads its payment page (not one it last saw paid, or run out more than a day ago) and asks Orboni to close it if it could still be paid and no payment is on its way on it. A page it left open then for the coin chosen on it is read again at its end, and asked to close an hour after it, while the donation is still Cancelled and nothing is paid or on its way on that page.
* **Orboni sends your site webhooks** about the payment to `/wp-json/orboni-givewp/v1/webhook`, signed with your endpoint's secret.
* The donor pays on Orboni's own payment page at `https://orboni.com/pay/…`.

Every request carries your Orboni secret key. Orboni's [Terms of Service](https://orboni.com/page/terms-of-service) and [Privacy Policy](https://orboni.com/page/privacy-policy) apply.

== Screenshots ==

1. "Crypto" on a donation form.
2. Orboni's payment page: the coin, the amount, the address and its QR code.
3. The plugin's settings in Donations → Settings → Payment Gateways → Orboni.
4. A donation paid with crypto, with Orboni's notes.

== Changelog ==

= 1.0.7 =
* Payment pages are now marked with your site's home address as saved in WordPress, not as a language plugin (WPML's language folders, say) or a request over https gives it, so a payment made while the donor browsed in another language is still recognised as your site's. Pages made by earlier versions are still recognised.
* A donation whose payment page runs out with nothing paid is no longer abandoned at once when the donor had chosen a coin on it: it stays Pending until an hour after the page's end, with a note, since the payment may have been sent from an exchange. A page closed or held for review in the Orboni dashboard does not hold it.
* A donor coming back from the payment page after you changed the donation's amount is no longer sent back to a page that asks another amount.
* When your site cannot send an email to its admin (a mailer that refuses it), the log says it could not be sent, instead of saying it was emailed.

= 1.0.6 =
* A donation paid through Orboni and then set back to Pending (by a donation screen opened before the payment, say) is no longer abandoned by GiveWP's weekly clean-up of week-old pending donations.
* A change made on a paid donation's screen is told apart: GiveWP's classic donation screen opened before the payment and saved after it asks you to set the donation back; one opened after the payment, and GiveWP 4's new donation screen, get a note and an email saying that the status was changed there.
* When a donation is cancelled by anything but someone who manages your donations (another plugin's scheduled task, a visitor's request), a payment page where the donor has chosen a coin is no longer closed at once: it stays open, with a note, since the donor may have sent the payment from an exchange, and is closed an hour after its end unless money is on its way on it. A donation you cancel still has the page closed.
* Money on its way, held for your review or part paid on the page of a donation you completed by hand, refunded or put in the trash, that then leaves the chain or is never confirmed, is now noted, with an email.
* A refunded donation, or one in the trash, gets the notes of a donation that no longer waits for a payment. A payment in full on the page of a donation already completed another way, refunded or put in the trash now emails you too; for a refunded one, or one in the trash, its note asks you to send the money back or record the payment by hand.
* More money arriving after a donation was paid now emails you too, once for its payment page, besides the note on the donation.
* Uninstalling also removes the donations' locks.

= 1.0.5 =
* When money that was on its way, held for your review, part paid, or paid short of an amount raised since, leaves the chain or is never confirmed, the donation no longer stays in Processing for good: it is Pending again, or Abandoned once its payment page has run out. A note says what happened, and you get an email.
* "Cancel and go back" no longer closes a payment page where the donor has chosen a coin, since they may have sent the payment from an exchange (the donation waits for that payment, with a note, once), nor one past its time, and no longer cancels its donation then.
* A payment page of another site or another donation (in a copy of your site's database, say) is never closed from your site.
* A paid donation set back to another status gets a note and an email: from its screen, as one opened before the payment and saved after it does, asking you to set it back; by another change, asking you to check it.
* Long form titles are shortened for the payment page without PHP's mbstring extension, which WordPress does not require.
* Money on its way, held for your review or part paid on the payment page of a donation that no longer waits for it (completed by hand, refunded or in the trash) is now noted on the donation when it is first seen; money held, or part paid that will not complete it, also emails you.

= 1.0.4 =
* While Orboni cannot be reached, cancelling, trashing or deleting donations, one or many, no longer waits for Orboni donation after donation (up to 40 seconds each): each payment page is asked once, with a five-second wait, and once Orboni does not answer, the rest of that request's pages are not asked. Each page left unread gets its note (a deleted donation, its log line), asking you to check it in the Orboni dashboard; none is ever closed unread.

= 1.0.3 =
* A donor who comes back from the payment page before paying is sent to that page again, instead of the donation's receipt. The return and cancel addresses name the payment page, and Cancel closes that page only.
* Scheduled checks go on for a day after the payment page expires (3, 8, 24 and 25 hours after it), since Orboni still completes a payment that arrives that late. Before, the last one was 65 minutes after, and a late payment with no webhook was not recorded.
* A payment on its way or held for your review is checked again, further apart over time, for 14 days, so the donation is completed once the payment is final or accepted, also without a webhook. A check that fails meanwhile is tried again for as long, not only for three days.
* A page Orboni does not know (after switching between test and live keys, say) is no longer read again every few minutes for three days.
* A donation cancelled, put in the trash or deleted (by you, by the donor's Cancel or by another plugin; GiveWP's own trash and delete in its donations list included) has its payment page closed at Orboni while it could still be paid: open, or expired less than a day ago and not held for review. Money sent to it then is held for your review in the Orboni dashboard. A note says so, or asks you to close the page there when that could not be done. A page with money on its way, part paid while open, or paid and not recorded yet is never closed, since that would hold the payment for review: a note asks you to check it in the Orboni dashboard. A page that cannot be read is not closed either: a note names it. A page last seen paid, or run out more than a day ago, is not asked about, so putting many old donations in the trash sends nothing to Orboni.
* A cancelled donation is no longer moved back to Processing when its payment changes: a note says what arrived. A payment Orboni completes in full still completes it.

= 1.0.2 =
* When the donation could not be updated, its payment is tried again for about three days: by the webhook, the donor's return or a scheduled check. Before, it could be lost, or saved without its transaction id.
* When another plugin stops GiveWP while it completes a donation, the receipt is sent and, if GiveWP's own steps had begun, a note says what to check. Those steps are not run twice.
* Scheduled checks find a payment that left the chain, for two days after the donation is paid, also when the webhook was lost. The donation is then taken off GiveWP's totals, and counted once when it is paid again. Before, it stayed in them and was counted twice.
* When a payment on its way is no longer on the chain, the donation is Pending again, or Abandoned once the page has expired.
* When a donation was completed by hand before its payment was recorded, the payment is added to it, with a note. A payment for a donation that was refunded or put in the trash is said in a note.
* A payment is recorded when the donation's payment method was changed while the page was open.
* An amount Orboni does not take is said on the form, instead of "not available right now".
* Uninstalling removes the plugin's scheduled checks, and Orboni as the default gateway.

= 1.0.1 =
* The notice that a newer GiveWP is needed shows on the Plugins screen only.

= 1.0.0 =
* First release: donations in 37 currencies, GiveWP's test mode with Orboni's test key, signed webhooks, read-backs without a webhook.
