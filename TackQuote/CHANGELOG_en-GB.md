# 0.7.4

* Fixed: in a German shop the quote button and the title of the quote window are German. Before, they
  read "Request a Quote" in every language. A button label you entered yourself is still shown as you
  wrote it, in every language.

# 0.7.3

* Fixed: when TackQuote refuses a quote request, the shopper reads your shop's own sentence with the
  name of the field to check, in English or German. Before, it could be a technical text. What
  TackQuote wrote is in Shopware's log. You can change the sentences under Settings > Snippets
  (`tackQuote.message`).

# 0.7.2

* Fixed: long option names in the size and color grid wrap and can be read in full. Before, they
  were cut with three dots.
* Fixed: on a gray page the small text of the grid can be read, and the grid's message no longer
  touches the buttons above it.
* Fixed: in a buy box on a shop page, the quote is for the variant chosen there. Before, it stayed
  the one the page was opened with.
* Fixed: the quote form starts with the quantity the shopper set on the product page, until they
  change it in the form, and shows only the newest message.

# 0.7.1

* Fixed: messages, order limits and quantity boxes of the size and color grid can now be read on
  gray page backgrounds. White, light and dark pages look as before.
* Fixed: a quote request names the chosen options of a variant, such as "Shirt (Red, S)", in the
  shopper's language. Before, it had only the product's name and number.

# 0.7.0

* Added: a size and color grid on products with 2 to 500 variants. Shoppers type a quantity
  for each variant and add them all to the cart, or ask for one quote for them, in one step.
  Off by default: turn on "Show a grid of sizes and colors on products with variants". It
  needs an API key and a TackQuote server that offers the grid; without either, or while
  TackQuote does not answer, the product page stays as it is.
* Added: the grid shows the price your cart charges, worked out by Shopware's own cart
  calculation. "Show prices in the grid to visitors who are not signed in" is on by default.
* Added: "Count all variants of a product together toward its advanced prices", off by
  default because it changes what your shop charges. With it, 5 red and 5 blue shirts both
  get the advanced price for 10. It uses only your own advanced prices and never makes a
  line more expensive. Products inside bundles, prices set by hand and prices set by another
  app stay as they are.
* Added: the grid needs an API key with the permission `storefront:read`. If your key does
  not have it, the plugin's settings page tells you to create a new key and paste it.
* Added: one quote request can hold several variants of a product. The list in the form is
  readable on a phone, with every "Remove" button in full.
* Fixed: quote-only mode stopped with an error on Shopware 6.5, which has no "log in as
  customer".

# 0.6.0

* Added: with an API key, a storefront quote request goes to TackQuote's Shopware route
  (`POST /integrations/shopware/quote-requests`). The quote is marked as coming from
  Shopware, the buyer is registered under your TackQuote buyer settings, the product is
  linked to your TackQuote catalogue, and the response carries the buyer's portal link.
  Without a key, or against a TackQuote server older than the route, the request uses the
  public tenant-slug endpoint as before.
* Added: orders are sent to TackQuote (`POST /integrations/shopware/order-sync`) when they
  are placed and when their payment is marked paid. New setting "Send orders to TackQuote"
  (on by default; needs the API key). A TackQuote outage never blocks a checkout.
* Changed: when a quote request fails, the shopper sees one fixed line ("We could not send
  your quote request right now..."). TackQuote's own message is shown only when it names a
  field the shopper can fix (HTTP 400 or 422); key, plan and server messages stay out of the
  storefront.
* Added: activating, deactivating and uninstalling the plugin tell TackQuote
  (`POST /integrations/shopware/plugin-lifecycle`, 3 s, only when TackQuote's ping lists
  `lifecycle`). A slow or older TackQuote never blocks the action.

# 0.5.1

* Fixed: a TackQuote form on your storefront now shrinks to fit a short form, or the
  confirmation after sending, instead of keeping its 640 px starting height. The first
  height message from the form lifts that starting minimum; the listener's checks and its
  100 to 10,000 px clamp are unchanged.

# 0.5.0

(Release v0.4.0 updated only the Shopware App, to 1.1.0; the plugin stayed at 0.3.0, so
these are the plugin's first changes since 0.3.0.)

* Added TackQuote forms on your storefront. A General form is a form you build in
  TackQuote under Forms, for any purpose. `{{ tackquote_form('contact-us') }}` in any
  storefront template shows it by framing its hosted page from the TackQuote website,
  which runs the form, its spam check and its limits, and receives the submission;
  nothing a visitor types reaches Shopware.
* `bin/console tackquote:general-forms:refresh [--sales-channel=<id>]` loads your forms
  from TackQuote (`GET /integrations/shopware/general-forms`, with the plugin's API key)
  and saves them for the storefront. The storefront never asks TackQuote. A malformed
  `--sales-channel` id is refused (exit 2) rather than refreshing the global list.
* Only a link of exactly TackQuote's shape is framed, checked again on every render. The
  frame is sandboxed, lazy, sends only the origin as referrer, and grows with the form.
* The inline height listener carries the request's CSP nonce when Shopware sets one.
* Calls that send the API key (`ping`, the form list) never follow a redirect.
* Uninstalling without "keep data" removes the saved form list.
* A drag-and-drop CMS element is not included yet: it needs an Administration build per
  Shopware major (webpack on 6.5/6.6, Vite on 6.7), which this single 6.5–6.7 package
  cannot carry.

# 0.3.0

* Added quote-only (B2B catalog) mode. A store can be switched so that adding to
  the cart is refused and customers request a quote instead — for every customer,
  for signed-out visitors only, or for chosen customer groups.
* The refusal is enforced on the server, in a decorated `CartItemAddRoute`, so
  the Store API and the storefront controllers are all covered rather than only
  the button being hidden.
* A cart that was already filled when the mode was switched on is blocked from
  ordering by a cart validator. Removing items still works, so a shopper is never
  stranded with a basket they can neither order nor empty.
* Administrators and API sources stay exempt, so the store remains testable while
  it is closed to customers.

# 0.2.0

* Storefront "Request a Quote" button.
