=== Orboni for Paid Member Subscriptions ===
Contributors: orboni
Tags: crypto, cryptocurrency, membership, usdt, bitcoin
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Take membership payments for Paid Member Subscriptions in USDT, USDC, BTC, ETH and more, paid straight to your own wallets.

== Description ==

Orboni adds "Crypto" to Paid Member Subscriptions' payment gateways. The member fills in your register form, chooses Crypto, presses Register, picks a coin on Orboni's payment page and pays from any wallet or exchange. The money goes straight to the wallet addresses you set in your Orboni dashboard; Orboni never receives, holds or forwards it. When the payment is final on the chain, the payment is marked Completed and the subscription is activated (or renewed, or moved to its new plan), and Paid Member Subscriptions sends its own emails, once.

It is for Paid Member Subscriptions 3.1.0 or later, and one-time payments: a sign-up, a new subscription, a renewal, an upgrade, a downgrade or a plan change, and "Retry payment" for a pending subscription. Paid Member Subscriptions Pro runs beside the free plugin and should work the same; that is unverified.

**What members can pay with**

* **USDT** on TRON, Ethereum, BNB Chain, Solana, TON, Polygon, Arbitrum, Optimism and Avalanche
* **USDC** on Ethereum, Base, Solana, Polygon, Arbitrum, Optimism, Avalanche, BNB Chain and Stellar
* **DAI** and **PYUSD**
* **BTC**, **ETH**, **BNB**, **SOL**, **TRX**, **POL**, **AVAX**, **LTC**, **DOGE**, **BCH**, **XRP**, **XLM** and TON's **GRAM**

The payment page offers only the coins you have set a wallet for in the Orboni dashboard.

**How it works**

* The member sends Paid Member Subscriptions' register form, or a form on their account page (Renew, Upgrade, Downgrade, Change, Retry payment), with Crypto chosen. Paid Member Subscriptions saves a pending payment (and, for a sign-up, the member's account and a pending subscription), and the member goes to Orboni's payment page, in their language, with the plan and the amount in your site's currency.
* The page shows the exact amount in the chosen coin, an address and a QR code, and follows the transfer on the chain.
* Orboni tells your site with a signed webhook, and the payment moves on: Pending while the transfer confirms, then Completed, with the payment page's session as its transaction. The member comes back to your Register Success Page (or their account page), which says what happened.
* Without a webhook the plugin still reads the payment back when the member returns, and checks again by itself: a few minutes after the payment page opens and after it expires, until a day after it expired (Orboni still completes a payment that arrives that late), and every few hours for up to 14 days while a payment is on its way or held for your review.

**Built for real memberships**

* A subscription paid with crypto does not renew by itself: crypto is sent from the member's wallet each time, so nothing can be charged later. Paid Member Subscriptions hides Crypto while "Automatically renew" is ticked, or for a plan set to renew automatically, and refuses such a checkout with it. A subscription paid with crypto runs to its end; the member renews it from their account page.
* While a renewal or a plan change waits for its crypto payment, the subscription stays as it is, as with Paid Member Subscriptions' PayPal. Paid, a renewal extends the subscription from its end (from the day of payment when it has expired), and an upgrade, a downgrade or a plan change moves it to the new plan from the day of payment, once.
* A plan's sign-up fee is part of the first payment. Crypto gives no free trial: Paid Member Subscriptions hides Crypto for a plan with a trial while another gateway that gives trials is on. Plans paid in installments are not offered with Crypto. Discount codes are in the amount asked; a code that makes the payment free is completed by Paid Member Subscriptions without any gateway.
* A payment page that ran out leaves the payment Pending for a day, while a late payment on it may still arrive, and the member can pay it again from the "Pay with crypto" link on the page they come back to. After that the payment is marked Failed, and the member pays again from their account page. Paid Member Subscriptions' "payment failed" email goes to the member then, unless they already made a newer payment for that subscription or it no longer waits for this one.
* Money that arrives after the subscription changed (abandoned, deleted, paid another way, renewed or moved to another plan meanwhile) is recorded on the payment, the subscription is left as it is (the member's PayPal subscriptions are not cancelled for it either), and you get one email to apply it by hand or send the money back.
* Underpaid payments, and payments held for your review, keep the payment Pending, and you get one email about money that waits for you, once per payment page and reason. A payment whose money leaves the chain (a reorganisation or a double spend) is marked Failed and the subscription is put back as it was: a new subscription expires, a renewal goes back to its earlier end, and a plan change to its earlier plan. Paid in full again, on any of its payment pages, the payment is completed again and the subscription given back; Paid Member Subscriptions' emails are not sent twice, and its discount code is not counted twice.
* A new try for a subscription (Retry payment, Renew, Change) is refused, with any payment method, while an earlier crypto payment of it has money on its way, held for your review or part paid, or while the member has chosen a coin on its open payment page and may be paying it; "Pay with crypto" takes them back to that page to finish it. Otherwise the earlier crypto page, nobody paying it, is closed when the new payment is made, and the earlier payment's "Pay with crypto" makes no new page while the newer payment is Pending, so a subscription is never paid twice by mistake.
* The payment page's back link closes the page while nothing is paid on it and no coin is chosen on it, from the browser that made the payment. A page where the member chose a coin (they may have sent it from an exchange), a page with a payment confirming, or one that has just run out, is not closed, so a payment sent in time is never held for review.
* Once a payment is complete (with crypto, or marked Completed by hand), its other payment pages, and those of its subscription's other crypto payments still waiting, with nothing paid and no coin chosen on them and still within their time, are closed at Orboni, so the subscription cannot be paid twice: once the answer to the request that completed it is sent, or, when Orboni's webhook completed it, about a minute later by WP-Cron. A page Orboni does not answer about is tried again at the payment's next check, set for it for up to 14 days however long ago the payment's own page ended.
* A payment that is deleted, or marked Failed or Refunded, and a subscription that is abandoned or deleted, have their crypto pages that can still be paid closed at Orboni: money that still arrives on one is held for your review in the Orboni dashboard. A page with a payment on its way is left open. When the member abandons the subscription themselves after choosing a coin on the payment page, that page is left open for now (they may have sent the payment from an exchange) and closed an hour after its end; a payment that arrives on it meanwhile is recorded, the subscription left abandoned, and you get a note and an email. Your own change on its screen closes it at once. A crypto payment you mark Completed by hand gives its subscription what it was for, as Paid Member Subscriptions' Manual payments do (or gives it back, when the payment's money had left the chain). One whose money left the chain, saved Completed again by its screen opened before that, is not given it again, and you get an email; set back to Failed, it waits for its money again as before. A paid crypto payment that its screen, opened before the payment was recorded and saved after it, sets to another status is noted on the payment and you get one email; one set so on purpose, or by something else, gets a note. Its subscription is left as it is.
* A plan under $1 is refused on the form before anything is saved. A payment Orboni cannot take at all (worth under $1 in another currency, or under the minimum of every network) is marked Failed, and the member is told why.
* What happened to each payment is in its Payment Logs (Paid Member Subscriptions → Payments → the payment).
* Test keys let you try the whole flow before you take real payments, with Paid Member Subscriptions' own Test Mode. Each payment keeps the mode it was made in: a test payment never gets a live payment page, nor a live one a test page.
* A visitor can open 20 crypto payment pages in 10 minutes.

Crypto works when your site's currency (Paid Member Subscriptions → Settings → Payments → Currency) is one of the 37 Orboni takes: US, Australian, Canadian, Hong Kong, New Zealand, Singapore and Taiwan dollars, euros, pounds, Swiss francs, złoty, Czech koruna, forints, lei, Danish, Swedish and Norwegian kroner, Icelandic króna, lira, yen, won, yuan, rupees, rupiah, ringgit, Philippine, Mexican, Argentine and Chilean pesos, baht, shekels, reais, rand, hryvnia, dirhams, riyals and đồng. Orboni turns the amount into dollars at the rate of the day (the European Central Bank's, or the market's for a currency the ECB does not publish), and the member pays that in the coin they pick. A payment is worth at least $1.

The guide: [orboni.com/docs/paid-member-subscriptions](https://orboni.com/docs/paid-member-subscriptions).

== Installation ==

1. Install and activate the plugin (Paid Member Subscriptions 3.1.0 or later must be active).
2. In Paid Member Subscriptions → Settings → Payments → General, check the Currency.
3. Sign up at [orboni.com](https://orboni.com), add a project and set the wallet addresses you want to be paid to.
4. In the Orboni dashboard, under Developers → API keys, copy the test secret key (`sk_test_…`) and the live secret key (`sk_live_…`).
5. In WordPress, go to Paid Member Subscriptions → Settings → Payments → Gateways. Switch on Crypto (Orboni) under Active Payment Gateways, and paste the keys into Live Secret Key and Test Secret Key under Crypto (Orboni).
6. In the Orboni dashboard, under Developers → Webhooks, add an endpoint at the Webhook URL shown there (`https://your-site.example/wp-json/orboni-paid-member-subscriptions/v1/webhook`), in test mode and in live mode, and paste their signing secrets (`whsec_…`) into Test Webhook Signing Secret and Live Webhook Signing Secret. Save Settings.
7. With Test Mode on (Payments → General), sign up for a plan with Crypto. Once it works, switch it off: payments then use the live key.

== Frequently Asked Questions ==

= Does Orboni hold my money? =

No. Members pay to the wallet addresses you set in your dashboard, and the money is yours from the moment it is on the chain. Orboni watches the chain and tells your site; it never has your keys or your coins.

= Can a subscription renew by itself? =

No. Crypto is sent from the member's wallet each time, so nothing can be charged later. Paid Member Subscriptions hides Crypto while "Automatically renew" is ticked and for plans set to renew automatically, and while Payments → General → Renewal is "Always renew automatically" Crypto is hidden for every plan that renews. A subscription paid with crypto runs to its end; Paid Member Subscriptions offers the member "Renew" on their account page in its last days, and they pay again.

= What about free trials, sign-up fees and installments? =

A sign-up fee is part of the first payment. Crypto gives no free trial and no installments: Paid Member Subscriptions hides Crypto for such a plan while another payment method that gives them is on.

= What happens when a member upgrades or renews? =

They choose the new plan, or Renew, on their account page, and pay with crypto. Until the payment is final their subscription stays as it is. Once it is, a renewal extends the subscription from its end, or from the day of payment when it has expired, and an upgrade, a downgrade or a plan change moves it to the new plan from the day of payment, once.

= How does Test Mode work with it? =

While Test Mode is on, new payments use the Test Secret Key and take no real money; switch it off and they use the Live Secret Key. Each payment keeps the mode it was made in: its payment pages, a new one from "Pay with crypto" included, are made and read back with the key of that mode. A payment on a page of the other mode does not complete it; its logs say so and you get an email. Without the key of the current mode, Crypto is not offered on your forms.

= What happens if a member sends too little or too much? =

Too little: the payment page asks for the rest, and the payment stays Pending with a note. If the page expires part paid, it stays Pending for you to settle with the member, and you get an email. Too much: the payment is completed, and its logs say how much arrived in all; send the difference back from your own wallet. Only a payment far above the amount (over twice it, and over $50 more) to a Bitcoin-style address is held for your review in the Orboni dashboard first, since it may be someone else's payment; it stays Pending until you accept it there.

= How do refunds work? =

The money is in your wallet, so you send a refund from there and record it in the Orboni dashboard. Then change the payment's status to Refunded on its screen in Paid Member Subscriptions → Payments, and change the subscription as you would for any refund.

= Where are the logs? =

What happened to each payment is in its Payment Logs (Paid Member Subscriptions → Payments → the payment). Requests and webhooks are written to the site's PHP error log (`wp-content/debug.log` with `WP_DEBUG_LOG` on), each line starting "Orboni for Paid Member Subscriptions:", while the gateway's Debug Log is switched on; errors are written either way. Keys and signing secrets are never logged.

= Is there a limit on crypto payments from one visitor? =

Yes: 20 tries to open a crypto payment page from one address in 10 minutes, whether Orboni opens it or refuses it; opening a payment page that is still open does not count. The address is the one your server sees. Behind a proxy or a CDN every member may arrive from the same address: the `orboni_paid_member_subscriptions_visitor_address` filter can give the visitor's own address (from the header your proxy sets), and `orboni_paid_member_subscriptions_limits` changes the numbers.

= Does it work with Paid Member Subscriptions Pro and its add-ons? =

Pro installs beside the free plugin, which stays active, so Crypto should work there too. It has not been tested with Pro. Its add-ons that change a payment's amount (Tax, Pay What You Want, Pro-rating, Multiple Currencies) are not tried; the payment page asks the amount Paid Member Subscriptions saves on the payment, which they set. Gift subscriptions and Order Bumps (one payment for several plans) cannot be paid with crypto: the form is refused before anything is saved, saying why.

= Does it work with Profile Builder's register form? =

Crypto is not offered on a Profile Builder register form that carries Paid Member Subscriptions' plans: Profile Builder saves those forms itself. Members sign up with crypto on Paid Member Subscriptions' own register form, and renew or change plans from its account page. With Profile Builder's Email Confirmation, the form Paid Member Subscriptions shows on the activation page offers Crypto.

= Can I use one Orboni project for several sites? =

Yes. Each site adds its own webhook endpoint, and each one acts only on its own payments.

== External services ==

This plugin connects to Orboni (https://orboni.com), the payment service it exists for. Without it the plugin does nothing.

* **When a member sends a form with Crypto chosen, or pays a payment again from its "Pay with crypto" link**, the plugin sends Orboni the payment's amount and currency, the plan's name, the payment's number, your site's name, the member's email address and language, the addresses to return the member to, the payment's, the subscription's and the plan's ids and a short hash of your site's address (to tell your sites apart). Orboni uses them to draw the payment page and to send the member a receipt.
* **When the member returns, when a webhook arrives, and in scheduled checks after the payment page is opened, for a day after it expires (up to 14 days while a payment is on its way or held for your review), and for two days after it is paid**, the plugin asks Orboni for the payment's status by its session id. When a member starts a new payment for a subscription, the plugin asks Orboni for the subscription's earlier crypto payment pages first. When the member leaves the payment page by its back link with nothing paid and no coin chosen on it, the plugin asks Orboni to close that page; when a new payment replaces it, or a payment or subscription is deleted, abandoned, paid another way, or marked Failed or Refunded, to close the pages that can still be paid; once a payment is complete, to close its other pages, and its subscription's other crypto payments' pages, with nothing paid and no coin chosen on them.
* **Orboni sends your site webhooks** about the payment to `/wp-json/orboni-paid-member-subscriptions/v1/webhook`, signed with your endpoint's secret.
* The member pays on Orboni's own payment page at `https://orboni.com/pay/…`.

Every request carries your Orboni secret key. Orboni's [Terms of Service](https://orboni.com/page/terms-of-service) and [Privacy Policy](https://orboni.com/page/privacy-policy) apply.

== Screenshots ==

1. Paid Member Subscriptions' register form with Crypto chosen, and the line saying where the member pays.
2. Orboni's payment page: the coin, the amount, the address and its QR code.
3. The gateway's settings in Paid Member Subscriptions → Settings → Payments → Gateways.
4. A payment completed with crypto in Paid Member Subscriptions → Payments, with its Crypto Payment details and logs.

== Changelog ==

= 1.0.1 =
* The email to you is logged as sent only when your site's mailer takes it; one it refuses is logged as not sent, and not tried again.
* New notes and emails: money gone from a page that had been paid, or from a page of a payment that no longer waits for it; money held, part paid or gone on another page of a payment already completed. More money after a payment was completed, and a payment's reversal on a payment you had marked Refunded, had a note only: they are emailed too now. Money on its way to a page of a payment that no longer waits for it gets a note, and an email once it lands or leaves the chain: such a page is checked for up to 14 days.
* Once a payment is complete (with crypto, or marked Completed by hand), its other payment pages, and those of its subscription's other crypto payments still waiting, with nothing paid and no coin chosen, still within their time, are closed at Orboni: when Orboni's webhook completed it, about a minute later by WP-Cron (or at the payment's next check), never while Orboni waits for the webhook's answer; otherwise once the answer to the request is sent. A page Orboni does not answer about is tried again at the payment's next check. A page where a coin was chosen, or past its time, is no longer closed then: a payment that still arrives on it gets a note and an email to send it back.
* When the member abandons a subscription after choosing a coin on its payment page, that page is left open and closed an hour after its end. Your own change still closes it at once.
* The back link from a page where a coin was chosen is noted on the payment, once; the member's way back from an older such page leads to that page. A new try refused while a coin is chosen on the open page links back to that page, an older page of the payment included.
* While another request is recording the payment, the member coming back, "Pay with crypto" and a new try for the subscription are told what the page shows: on its way only when it covers the payment, "does not cover" when it does not. "Pay with crypto" said "could not be checked" then.
* A paid payment set back by its screen, opened before the payment was recorded and saved after it, gets a note and an email; one set so on purpose on its screen, or by something else, gets a note only (an edit to Refunded emailed nobody before; any other edit did).
* A payment page Orboni keeps open past its end is checked again every quarter of an hour while it stays open, and the payment is marked Failed a day after it really ran out.
* A close kept for a completed payment closes only the pages it was kept for: a payment of the subscription started after it keeps its page. Completed again after its money left the chain, the pages made meanwhile are closed too. A close Orboni did not answer is checked again by itself for up to 14 days, however long ago the payment's page ended.
* A payment whose crypto money left the chain, saved Completed again by its screen opened before that, gets a note and an email, and its subscription is not given again (the money is not in your wallet); one marked Completed on its screen on purpose gets a note, and its subscription back as before. Set back to Failed after such a stale save, as its email says, the payment waits for its money again as before, and is given its subscription again when it is paid in full. A screen opened before a second reversal on the same page counts as stale too, and a stale save after each reversal, or each payment, gets its own email.
* The member's "Abandon" after Orboni held the payment page open past its end counts the page's end from when it really ran out, so a page with a coin chosen is left open for the hour after it; an "Abandon" again never moves a page's end earlier.
* A payment on its way to a page of a payment that no longer waits for it is noted once, not again as the page's status moves on.
* A scheduled check that fails is set again for later.
* Uninstalling also removes the plugin's locks, the closes it kept for later and their scheduled events.

= 1.0.0 =
* First release: crypto among Paid Member Subscriptions' payment gateways for one-time payments of sign-ups, renewals, plan changes and retries, with a live and a test key that follow Paid Member Subscriptions' Test Mode, its emails sent once, the subscription put back when a payment leaves the chain, read-backs without a webhook, and paying a pending payment again from its "Pay with crypto" link.
