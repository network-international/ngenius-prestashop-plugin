# Changelog

## [[1.4.0]](https://github.com/network-international/ngenius-prestashop-plugin/releases/tag/1.4.0)

### Added

- Support for PrestaShop 9.x compatibility.
- Updated the UAE onboarding link to the current apply.network.ae self-onboarding production address, and kept the KSA onboarding link on the KSA self-onboarding address. Existing wording, styling and plugin behaviour are preserved.
- Full compatibility with PHP 8.3 including replacement of deprecated functions and classes.
- Migration of Smarty templates to Twig syntax for alignment with PrestaShop 9.
- KSA wallet payment details are now saved on the transaction record, including whether Saudi payment is enabled, whether Samsung Pay v2 was used, and the masked virtual PAN. These values are stored on the initial payment callback and on capture, and they remain empty when the gateway does not send them.
- Void support for authorised SAR payments. The void request includes the full authorised amount, while UAE voids continue to send an empty body.
- Account funding transaction support for cross-border payments, with a merchant toggle, a purpose-of-payment fallback of up to 12 characters, and a payment facilitator name of up to 25 characters.
- A Beneficiary Details section at checkout to capture the recipient name and purpose of payment when account funding transactions are enabled. Billing details are mapped to the sender and account-owner fields on the payment request, and a blank purpose uses the merchant fallback.

### Security

- Important security update: we recommend that all merchants update.

### Changed

- Replaced all instances of Tools::redirectLink with Tools::redirect.
- Replaced Order::getOrderByCartId with Order::getByCartId.
- Implemented dependency injection using Symfony SessionInterface to replace direct session access.
- Updated the N-Genius common library to v1.4.2. Requests to the gateway now give up after 30 seconds, or after 10 seconds when no connection can be made, a refund is sent to the refund link of the payment and no longer to its cancel link, and the captured amount is the total of all successful captures.
- Debug logs now record identifiers, amounts and outcomes only. API keys, access tokens, request headers, customer names, addresses, phone numbers, email addresses and full gateway responses are no longer written to the log files.
- Debug is now set to No on a new installation, and No is listed first in the Debug setting.
- A China UnionPay refund that the gateway has accepted but not yet confirmed now shows a "Refund requested - awaiting China UnionPay confirmation" notice and order message with the requested amount.
- A refund, capture or void that was sent to the gateway and got no readable reply now shows a notice that N-Genius did not confirm it and that it may still have been applied, asking the merchant to check the transaction in the N-Genius portal before retrying. A request the gateway declines, or one that could not be sent, keeps its existing message.

### Fixed

- Addressed PrestaShop 9 and Symfony 6.4 breaking changes to ensure stable order capture and status handling.
- Improved defensive handling of order statuses and internal module triggers.
- Enhanced refund panel logic to correctly reflect captured amounts and full refunds.
- Removed redundant code and procedurally generated comments.
- A repeated void of an already reversed authorisation now shows an admin notice and does not send a duplicate request.
- Checkout now states when a recipient name or purpose of payment is required for an account funding transaction, so an incomplete request is not sent.
- The order lookup made before a refund now gives up after 30 seconds, and a refund is declined cleanly when that lookup fails.
- A void is now recorded only when the gateway confirms the reversal. When the gateway reply is missing or cannot be read, the admin sees a failure notice and the order status is left unchanged.
- The API Key setting is now a password field that is never pre-filled with the saved key. Leaving it blank keeps the saved key, and typing a new key replaces it.
- Saving the settings no longer clears the token of the cron address. A missing token is generated again when the settings page is opened, and the cron address no longer accepts an empty token.
- The N-Genius box on the back-office order page no longer raises a script error.
- Opening the payment return address again for an order whose payment has already been recorded now shows the order confirmation and leaves the order status, its history and its payment record unchanged, including after a void or a refund.
- A successful refund from the back-office order page now shows a confirmation notice for a full or a partial refund.
- When the payment result cannot be read as the shopper returns to the store, the pending payment record is now kept for the scheduled status check, and the shopper sees a "Your payment is being confirmed" page in place of a declined message.
- Returning to the store with a payment reference that the store does not hold now shows the failed order page in place of a server error.
- When the gateway does not answer, a payment request is no longer sent without an access token, an authorise or purchase checkout fails with the standard payment error, and the scheduled status check leaves the payment pending so that the next run checks it again.

## [[1.3.1]](https://github.com/network-international/ngenius-prestashop-plugin/releases/tag/1.3.1)

### Added

- Onboarding Link in Plugin Interface: Added an accessible link within the WooCommerce plugin interface that redirects merchants to the onboarding site for e-commerce payment solutions. The link is prominently placed in the plugin's settings panel, ensuring easy access for merchants to initiate the onboarding process.

## [[1.3.0]](https://github.com/network-international/ngenius-prestashop-plugin/releases/tag/1.3.0)

### Added

- **Manual Payment Links**: Added functionality to generate and manage manual payment links for enhanced flexibility in
  transaction processing.
- **Updated Branding**: Replaced outdated Network logo with the latest version for consistent branding across the
  plugin.

### Fixed

- Minor bug fixes and code quality improvements to enhance overall plugin stability and performance.

## [[1.2.0]](https://github.com/network-international/ngenius-prestashop-plugin/releases/tag/1.2.0)

### Added

- Introduced a Continue Shopping button for improved user navigation.

### Changed

- Updated the payment method name to “N-Genius Online by Network” for better brand consistency.

### Fixed

- Resolved an issue where the Refund button was incorrectly displayed after voiding a transaction.

## [[1.1.1]](https://github.com/network-international/ngenius-prestashop-plugin/releases/tag/1.1.1)

### Fixed

- Corrected logging issues in the cron process to ensure accurate log entries.
- Enhanced value formatting to prevent floating-point arithmetic errors.

## [[1.1.0]](https://github.com/network-international/ngenius-prestashop-plugin/releases/tag/1.1.0)

### Added

- Compatibility tested on PrestaShop 8.1.7.
- Added mandatory VISA fields to the Order API request body.
- Enhanced abandoned orders cron plugin.
- Added cron debugging tool.
- Updated to N-Genius Common Class 1.0.9.

### Fixed

- General bug fixes and improvements.

## [[1.0.2]](https://github.com/network-international/ngenius-prestashop-plugin/releases/tag/1.0.2)

### Added

- Compatibility tested on PrestaShop 8.1.2.
- Update for PHP 8.0 support.

## [[1.0.1]](https://github.com/network-international/ngenius-prestashop-plugin/releases/tag/1.0.1)

### Added

- Compatibility tested on PrestaShop 1.7.8.7.
- Added Outlet 2 Reference ID and currencies override feature.

### Fixed

- Bug fixes and code quality improvements.

## [[1.0.0]](https://github.com/network-international/ngenius-prestashop-plugin/releases/tag/1.0.0)

### Added

- Initial release.
