# Architecture

How Drive-Thru Plus is put together, and the rules that keep it safe to grow.
Read this before adding a model, a permission, a panel page or a translation.

## 1. Shape of the system

```
Platform (super admin + platform staff)          → Filament panel  /admin
  └── Restaurant (tenant, a paying client)        → Filament panel  /app/{restaurant-slug}
        ├── Positions (permission sets)
        ├── Employees (user ↔ restaurant membership, position, status)
        └── … branches, menu, customers, orders (later phases)
Public website                                     → Blade + Livewire  /
Customer ordering app (Phase 4)                    → Livewire PWA  /{restaurant}
Ops screens (Phase 5)                              → Livewire + Reverb /ops/…
```

## 2. Code layout

```
app/
  Domain/                      business logic, framework-light
    Access/                    permissions, positions, platform roles
      Enums/                   PlatformPermission, RestaurantPermission (+ labels)
      Models/                  Position, PlatformRole
      DefaultPositions.php     built-in positions every restaurant starts with
    Security/                  login lockout, alerts, device sessions
    Staff/                     Employee (membership) + status
    Tenancy/                   Restaurant, TenantContext, BelongsToRestaurant, actions
  Filament/                    UI only: panels call Domain actions
    Admin/ App/                per-panel pages, resources, widgets
    Concerns/ConfiguresPanel   shared brand, theme, security, locale for both panels
  Http/Middleware/             SetLocale, NormalizeDigits, ApplyTenantContext
  Support/                     Locales, Digits, Greeting, Palette, UserAgent
```

**Rules**
- Business rules live in `app/Domain/*/Actions` (single-purpose classes). Filament pages, Livewire components and controllers stay thin and call actions.
- Enums carry their own labels through `lang/*` files. Never hard-code a user-visible string.
- Every class starts with `declare(strict_types=1);`.

## 3. Multi-tenancy (one database, row-level isolation)

- The tenant is `App\Domain\Tenancy\Models\Restaurant`.
- `TenantContext` (scoped singleton) holds the restaurant the current request or job acts for. The restaurant panel fills it from Filament's tenant (`ApplyTenantContext`). Jobs and commands use `$context->run($restaurant, fn () => …)`.
- Every model that has a `restaurant_id` column **must** use `BelongsToRestaurant`. The trait:
  - scopes every query to the current restaurant,
  - fills `restaurant_id` on create (and **throws** if there is no tenant and none was given),
  - **throws** if a record's `restaurant_id` is ever changed.
- To read across restaurants (platform code that already authorized the caller), call `Model::withoutTenancy()` explicitly.
- `tests/Feature/Tenancy/TenantIsolationTest.php` scans every model and **fails CI** if a tenant table's model forgets the trait.

## 4. Authorization

Two permission catalogues, both PHP enums:

| Enum | Who | Granted through |
|---|---|---|
| `PlatformPermission` | platform staff | `PlatformRole` (super admin implicitly has all) |
| `RestaurantPermission` | restaurant team | `Position` (owner implicitly has all) |

- Every case has a label, a plain-language description and a group in `lang/{ar,en}/permissions.php`, so the position editor in Phase 2 builds itself from the enum.
- Gates are registered for every case: `platform.clients.manage`, `restaurant.menu.manage`, … Restaurant gates resolve the restaurant from `TenantContext` when none is passed.
- **No `Gate::before`.** `User::hasPlatformPermission()` / `hasRestaurantPermission()` grant an **active** super admin everything; deactivated accounts get nothing anywhere. Every admin resource has a policy in `app/Policies` (using `Concerns\ChecksPlatformPermission`), so policies are the single, testable source of truth, and a policy can still deny a super admin (e.g. deleting a built-in role).
- Panel access: `/admin` = super admin or platform staff. `/app` = active membership of that restaurant. Invited or suspended members are refused.
- The super admin is created **only** by `php artisan platform:install`. `is_super_admin` is not mass assignable, and a test enforces that.

> Decision: we use our own `Position`/`PlatformRole` models instead of spatie/laravel-permission teams. Positions are per-restaurant, custom and described in plain language, and one employee belongs to many restaurants. A small enum-backed model keeps this explicit, fast and fully tested.

### 4.1 SaaS core (Phase 1)

- **Billing** (`app/Domain/Billing`): money is integer minor units (`Money`; KWD/BHD/OMR/JOD use 3 decimals). `Sequence` hands out gap-free invoice numbers `DTP-YYYY-00001` inside the issuing transaction. `RunBillingCycle` (scheduled `billing:run`, daily 05:30 Asia/Qatar) moves subscriptions forward: trial end → active + invoice; period end → renewal + invoice (catching up missed periods); overdue → past due; grace passed → suspended with reason `billing:unpaid`. `MarkInvoicePaid` reactivates **only** billing suspensions, never a manual one. `InvoicePdf` renders bilingual PDFs with mPDF (Arabic shaping via xbriyaz).
- **Invitations** (`UserInvitation`): only a SHA-256 hash of the token is stored; links last 7 days. Expired links show a friendly page (HTTP 410), and unknown links return 404. The same flow serves owners and platform staff.
- **Impersonation** (`Access\Impersonation`): the admin's id and reason are kept in the session. The session password hash is re-pinned so `AuthenticateSession` doesn't log anyone out. `GuardImpersonation` blocks profile, sessions and 2FA pages. Start and end are both audited, and a floating pill offers "Return to platform".
- **Growth**: `SubmitLead` (rate limiter `leads`: 3/min, 20/day; honeypot; 24h dedupe by email) → `NewLeadReceived` to staff with `leads.manage` + `LeadAcknowledgement` to the visitor. `ConvertLead` runs `OnboardClient`, the same action as the wizard.
- **Platform settings** (`PlatformSettings`): a cached key/value store with typed defaults. **Announcements** are scheduled, targeted (`everyone` / `owners`) and dismissible per user, and the workspace renders them through the `workspace-notices` Livewire component.

### 4.2 Restaurant workspace (Phase 2)

- **Branch scope.** An `Employee` covers every branch when `is_owner` or `all_branches`; otherwise it covers its `branch_employee` rows. `Employee::branchIds()` returns `null` for "all" and a list otherwise. `App\Filament\App\Workspace::scopeToBranches()` applies that to any query: the Branches, Screens, Team and Links pages all use it, so branch managers only ever see their branches.
- **Escalation guard** (`Domain\Staff\StaffGuard`): only owners and platform admins are unrestricted. Everyone else can only grant permissions they hold, only assign branches they cover (never "all"), never change the owner or themselves, and never manage someone more powerful. Enforced in the actions (`InviteEmployee`, `UpdateEmployee`, `ChangeEmployeeStatus`, `SetEmployeePin`, `SavePosition`) and mirrored in `EmployeePolicy` and `PositionPolicy` for the UI.
- **Workspace policies** (`Policies\Concerns\ChecksRestaurantPermission`): the current restaurant comes from `TenantContext`. In the platform console (no tenant) staff with `clients.view` may only list, never change. `BranchPolicy::operate` (hours, closures, pause, busy) is separate from `update` (branch details), so branch managers get exactly the live controls.
- **Branch schedule** (`Domain\Branches\BranchSchedule`): precedence is switched off → paused → closure → weekly hours; no hours at all = open around the clock. Shifts may be split and may run past midnight (`closes_at ≤ opens_at`). Everything runs in the restaurant's timezone, and times are stored as wall-clock `HH:MM` (Filament time pickers are pinned to UTC so they never shift them). `reopensAt()` answers "taking orders again at", including a pause that outlasts the shift.
- **Screens** (`Device`): `CreateDevice` / `IssuePairingCode` give a 6-digit code (SHA-256 stored, 15 min, unique among live codes). `PairDevice` burns it under a row lock and returns a 64-char token (hash stored) that lives in the encrypted, HTTP-only `dtp_screen` cookie for about 5 years. `AuthenticateDevice` resolves it, sets the tenant and throttles `last_seen_at` writes to every 30 s. Revoking or re-pairing invalidates the old token immediately. Online means a heartbeat within 90 s.
- **PINs** are an HMAC-SHA256 of `restaurant_id|pin` keyed with `APP_KEY`, so they're unique per restaurant and checkable without storing the PIN.
- **Plan limits** (`Billing\PlanLimits`): enforced inside the creating transaction with a row lock on the restaurant, so parallel requests can't exceed the limit. `PlanLimitReached` carries a translated, plural-aware message.
- **Public links:** `/{restaurant}` and `/{restaurant}/{branch}` are registered last, and their slug pattern excludes every reserved platform path (`CreateRestaurant::publicSlugPattern()`), so `/admin/login`, `/pair`, `/screen` etc. can never resolve as a restaurant. Unknown slugs get a branded "restaurant not found" page and paused clients a 503 "temporarily unavailable". QR codes (chillerlan, ECC level M) and the A5 poster (mPDF) are generated on our servers.
- **Setup checklist** (`Tenancy\SetupChecklist`) is computed from data, never stored, except two markers in `restaurants.settings.onboarding` (QR downloaded, checklist dismissed).

### 4.3 Menu engine (Phase 3)

- **One question, one place:** `Domain\Menu\BranchMenu::offer(product, branch, setting, at)` returns a `ProductOffer`: base and final price (branch override, then the item's discount), stock left today, and, when it can't be ordered, an `Unavailability` reason. The reasons, in precedence order, are switched off → section hidden → not served here → out of stock today → sold out → outside schedule. Guests still see sold-out and "not now" items (greyed); the others are hidden.
- **Local time everywhere:** "out of stock today" stores the branch's next local midnight in UTC. Daily stock refills lazily: a `stock_date` different from the local date means a fresh day, so no cron is needed. Schedules use `MenuSchedule::isActiveAt(local)`, and a window ending at or before it starts runs past midnight and belongs to the day it started.
- **Caching:** `MenuCache` keeps a per-restaurant version number; `BustsMenuCache` bumps it on any save or delete of a catalog model (and the editor bumps it after pivot syncs). The catalog (sections → items → option groups → meal slots) is cached as models under that version. Branch settings (`branch_products`) are never cached and are read in one query per page. Laravel 13 only unserializes allow-listed classes; `config/cache.php` lists exactly the menu models, enums and collections.
- **Money:** prices are minor units in the database; `Filament\Support\MoneyInput` shows major units and converts on save. Bulk price changes are computed by `BulkPriceUpdate::preview()` and applied exactly as previewed in one transaction (one cache bump, one audit entry).
- **Excel** (`MenuSpreadsheet`, OpenSpout): rows match by id, then SKU; unknown sections are created. `parse()` validates everything without writing; `apply()` runs in one transaction, so imports are all-or-nothing.
- **Images:** `ProcessProductImage` runs after the response (GD) and stores 400/800 px WebP and AVIF variants; `Product::imageUrl($width, $format)` picks the closest one and falls back to the original.
- **Permissions:** `menu.manage` covers the catalog screens (`MenuPolicy`, shared by every catalog model); `menu.availability` covers the Branch menu screen, limited to branches the person covers, and only `menu.manage` can set branch prices.

### 4.4 Guest ordering (Phase 4)

- **Guests are not users.** A customer belongs to one restaurant (`unique(restaurant_id, phone)`). `Domain\Customers\CustomerAuth` signs them in per restaurant with a random token kept in the session (only its SHA-256 is stored in `customer_sessions`, so devices can be listed and signed out). Signing in regenerates the session id. Signed in at restaurant A means nothing at restaurant B.
- **Codes:** `SendOtp` / `VerifyOtp`: HMAC-hashed 6-digit codes, 5-minute expiry, 30 s between sends, 5 sends per phone and 10 per IP per 10 minutes (rate limiter), 5 attempts. Messages go through `Messenger` (channel order from platform settings: WhatsApp, then SMS; the local `LogChannel` never logs the text). The code is shown on screen only in `local` and `testing`.
- **The bag holds ids, never prices.** `Ordering\Cart` keeps lines (product, quantity, option ids, meal choices, notes) in the session per restaurant. `CartPricer` prices them for the branch at the given time: availability, option rules, nested groups, meal parts, service fee then VAT. The bag, checkout and `PlaceOrder` all use it, so the UI always shows the server's numbers.
- **Placing an order** (`PlaceOrder`) runs in one transaction with the branch row locked: capacity per 15-minute slot (`Capacity`), re-pricing, stock (`BranchStock::consume`), snapshot of items, options and the car, then the first history entry through `TransitionOrder::start`. The checkout keeps one idempotency key per visit, and `unique(restaurant_id, idempotency_key)` turns a racing second tap into the first order.
- **Timing:** now, a delay (5–240 min), "when I'm on my way" (`prepare_at` stays empty until `MarkOnTheWay`) or a scheduled time (15 min to 7 days ahead). A capacity rejection carries the next free slot; the checkout moves it to the first time a scheduled order accepts.
- **Payments:** `Payments\Contracts\PaymentGateway`, bound to `FakeGateway`. Online methods start as `pending_payment`; `CompletePayment` (idempotent) marks the payment and moves the order to `received`. Return URLs must stay on this site.
- **Order page access:** the short code works as a share link and shows progress only. The pickup code, QR (`{short_code}-{pickup_code}`, scanned at the window in Phase 5), receipt and actions need the guest who placed it.
- **Livewire pages** (`App\Livewire\Customer\*`) share `Concerns\GuestPage` (locked restaurant, guest, bag, layout) and `Concerns\SignsInWithPhone`. Everything the browser sends is re-checked on the server.

### 4.5 Live operations (Phase 5)

- **State machine:** `OrderStatus::next()` is the normal map; `canOverrideTo()` covers override moves. `TransitionOrder` is the only writer: it reads the row, checks the move, then saves with `UPDATE … WHERE id = ? AND status = <read status>` (compare-and-set). Zero rows updated means someone else moved it first (`InvalidTransition::stale`). Status times (`received_at`, `preparing_at`, `ready_at`, `picked_up_at`, `cancelled_at`) are stamped there. The database refuses unknown statuses (SQLite triggers, CHECK constraint elsewhere).
- **Held orders:** `PlaceOrder::startingStatus()` puts later starts and "when I'm on my way" orders in `scheduled`. `QueueScheduledRelease` queues `ReleaseScheduledOrder` for `prepare_at`; `orders:release` runs every minute as the safety net. `MarkOnTheWay`, `MarkArrived` and an approach ping release "on my way" orders.
- **Operations desk:** screens and staff never call the actions directly. `Operations\Operator` describes who acts (staff: position permissions + covered branches; paired device: permissions by kind, its own branch only, and its station), and `Operations\OrderDesk` checks it before every action (advance, complete, cancel, re-enable, reset, set status, collect payment, arrival, station done, pickup lookup). Refusals are `OperationRefused` with a message for the screen.
- **Realtime:** `OrderStatusChanged` and `OrderUpdated` (facts such as arrival, location, station done, payment) are turned into `OrderBroadcast` by `BroadcastOrderChange`, after commit, on `branch.{id}.orders`, `restaurant.{id}.dashboard`, `order.{code}` and `platform.dashboard`. Payloads carry ids, status and times only. A broadcast failure is reported and never blocks the order. Staff channels are authorised by `Realtime\ChannelAccess` through `routes/channels.php`; paired screens and guests by `RealtimeAuthController` (`/realtime/auth`). `resources/js/live.js` subscribes any element with `data-live-channel` and emits `live-update` / `live-status` DOM events; pages re-render from the server on each event and resync after a reconnect.
- **Screens:** Livewire components in `App\Livewire\Ops` share `Concerns\OpsScreen` (device re-checked from its cookie on every request, or the signed-in user). The same components run at `/screen` (paired device, by kind) and `/ops/{restaurant}/{branch}/{screen}` (staff). Timers tick from one Alpine clock store; the chime is generated with WebAudio (no files).
- **Load and pulse:** `KitchenLoad` (scoped per request) gives the estimate and busy level from real prep times, the queue and busy mode. `BranchPulse` gives the screens' numbers (counts, delays, guests waiting, sales vs yesterday and last week at the same time of day, hourly series, alerts, health).
- **Guest location:** opt-in only. `TrackGuestLocation` keeps the last position and distance on the order for that trip, ignores pings faster than the branch interval, raises the approach alert once and auto-arrives inside the arrival radius when the branch allows it. A refusal is recorded (`location_denied_at`) so staff see "location off".

### 4.6 Payments, notifications & integrations (Phase 6)

- **Providers:** every outside call goes through `Integrations\ProviderClient` (timeout, one retry on network errors, a `provider_calls` row with status and duration, never the body or secrets). A restaurant's own accounts live in `integrations` (one row per kind: payments, printing, POS) with `encrypted:array` credentials that are write-only in the UI; `SaveIntegration` audits key names only and resets `verified_at` when keys change. Platform accounts (WhatsApp, SMSala, VAPID) come from `.env`.
- **Payments:** `GatewayResolver` picks the restaurant's SADAD integration (QAR only), else the Fake gateway outside production, else none (pay at the window). `StartPayment` → redirect to SADAD's signed checkout → `SadadNotification` verifies the checksum with the key for the payment's mode and the amount, then `CompletePayment`. The webhook always answers 200 and never trusts a callback without a valid checksum. `RefundPayment` reserves the amount under a row lock before calling the provider, then records success or failure (failure gives the amount back and raises a critical alert). Counter payments (`Payment::COUNTER`) never reach a provider. `payments:expire` settles unpaid orders by asking the provider before cancelling. A payment that lands after the order was cancelled is refunded automatically.
- **Messaging:** `Messenger` tries WhatsApp Cloud (templates, see `docs/WHATSAPP_TEMPLATES.md`) then SMSala, logging each attempt in `message_deliveries` (masked and hashed number, provider id, status that only moves forward). Guest messages (received, ready, receipt) go once per order and respect the guest's preferences.
- **Alerts:** `Notifications\Alerts\OpsAlert` (kinds in `AlertKind`) goes to the people who run the branch (`StaffAlerts`: active staff with "Run a branch" covering it, and the owner). Channels: the Filament bell (database) and a broadcast on `App.Models.User.{id}` named `database-notifications.sent`, so the bell refreshes itself and `live.js` emits `live-alert` (chime and toast); web push per subscribed browser; WhatsApp for those who opted in; email for critical alerts. Quiet hours (restaurant time, may cross midnight) hold back push and WhatsApp for routine alerts. `ops:alerts` (every minute) finds late orders, guests waiting and overloaded kitchens, claiming `delay_alerted_at` / `wait_alerted_at` with compare-and-set so an order alerts once.
- **Web push:** VAPID keys from `webpush:keys`; `PushTransport` (`VapidTransport` in production) behind `WebPushSender`, which drops expired subscriptions. `resources/js/push.js` exposes `window.dtpPush` (state, enable, disable) for the staff Alerts page and the guest order page; `public/sw.js` shows the notification and focuses or opens its link.
- **Screens: PIN step-up:** on a paired screen, refunds and status overrides ask for a staff PIN (`ScreenPin`: HMAC lookup, 5 wrong PINs lock the screen for 5 minutes, audit entry). The action then runs as that person (`Operator::staffOnDevice`: their permissions, the screen's branch only), so the history names them.
- **Outgoing webhooks:** `DispatchWebhook` freezes the payload (`OrderPayload`, also used by the API) into one `webhook_deliveries` row per subscribed endpoint and queues `DeliverWebhook`. `SendWebhookDelivery` claims the attempt, re-checks the URL (`SafeUrl`: HTTPS, public addresses only, no redirects), signs with `X-DTP-Signature: t=…,v1=HMAC-SHA256("t.body")`, and schedules retries (1 min … 12 h) picked up by `webhooks:retry`. An endpoint that only fails for 72 hours is switched off and the owner gets a critical alert. The event id is stable across retries and replays.
- **Public API v1:** `routes/api.php`, Sanctum tokens owned by `ApiClient` (never a person), scopes `orders:read|write`, `menu:read|write` checked on both the client and the token, the client's restaurant set as tenant by `AuthenticateApiClient`, per-key rate limit. Status changes go through `OrderDesk` with `Operator::integration` (moves and cancels, never overrides or refunds; history actor `integration`). `OpenApi` is the single description behind `/api/v1/openapi.json` and `/developers/api`.
- **POS:** `PosDriver` with `GenericPosDriver` (HTTPS POST of `OrderPayload`, bearer key + signature, keeps the POS reference). `SendAcceptedOrdersToPos` queues `PushOrderToPos` when an order is received; outcome on the order (`pos_reference`, `pos_synced_at`, `pos_error`), shown on the live board.
- **Printing:** `PrintOrder` uses the branch's PrintNode printers when set up, else the browser print dialog with an 80 mm ticket (`TicketRenderer`).
- **Health:** `ProviderHealth` summarises `provider_calls` per provider for the platform Health page; `providers:watch` (every 5 minutes) alerts super admins when one fails most of its calls.

### 4.7 Loyalty and promotions (Phase 7A)

- **Points ledger:** `Loyalty\Points` is the only writer. Credits are lots (`loyalty_ledger.remaining`, `expires_at` from the program). Debits spend the soonest-expiring lots first under a lock on the customer row, so `customers.points_balance` always equals the sum of the ledger and of the unspent lots (tested with random operations). Types: earn, bonus, redeem, reverse, returned, expire, adjust.
- **Program:** `LoyaltyProgram` has no defaults; `isActive()` needs every value set. Tiers (`Tiers`) come from earn + bonus − reverse points within `tier_window_months`. Earn boosts (`EarnRules`) take the strongest live match on product, category or branch.
- **Pricing:** `CartPricer::price($branch, $lines, $at, ?CheckoutBenefits)` applies, in order:
  1. `PromotionEngine::apply()` (pure: eligibility in restaurant time, amounts, stacking, cap at the subtotal; the entered coupon always applies);
  2. a wallet reward (`RewardPricer`);
  3. points (`PointsRedemption::clamp`, on what is left).

  Fee and tax are on the net. Each discount is an `Adjustment` (kind, source, bilingual label, amount, bonus points). Plan features gate promotions and loyalty.
- **Placing:** `PlaceOrder` re-prices inside its transaction and calls `RecordBenefits`. It rejects with `benefit_changed` when what the guest chose is no longer what the cart gives. It locks promotion, coupon, wallet and customer rows, re-checks the limits, writes `promotion_redemptions`, marks the reward used, debits points and stores `order_adjustments`.
- **Lifecycle listeners:**
  - `AwardPointsOnPickup` (once per order; the line share of the paid amount × boost × tier, plus bonus points).
  - `ReturnBenefitsOnCancel` (points as a fresh lot, wallet reward, redemptions released and use counts decremented).
  - `ReversePointsOnRefund` (proportional, never more than earned or than the balance).
  - `loyalty:maintain` daily at 03:30 Doha (expire lots and rewards, recompute tiers; idempotent).
- **Owner UI:** "Loyalty & offers" group: `LoyaltySettings` page (repeaters synced on save), `RewardResource`, `PromotionResource` with `CouponsRelationManager` (`GenerateCoupons`). Policies: `RewardPolicy` (ManageLoyalty) and `PromotionPolicy` (ManagePromotions) over `GrowthPolicy`.
- **Guest UI:** checkout savings card (`Checkout::applyCoupon/chooseReward/togglePoints`), `/{restaurant}/rewards` (`Customer\Rewards`; `rewards` is a reserved branch code).

### 4.8 CRM, campaigns, QR codes and referrals (Phase 7B)

- **Guest stats and segments:** `Crm\GuestStats` keeps per-guest totals from picked-up orders only (first and last order, count, 90-day orders and spend, average order) in one grouped query; `RefreshGuestStats` updates one guest at pickup. `Crm\Segments::compute()` rebuilds `customer_segments` (New, Regular, VIP, High spender, At risk, Inactive, Frequent buyer per product) from `CrmSettings` (`restaurants.settings.crm`); `crm:segments` runs daily at 04:00 Doha. A restaurant with no orders gets empty segments.
- **Consent:** marketing goes only to guests with offers consent. `Crm\Consent` gives it (checkout, account, QR or invite page, with the wording version) and withdraws it (account, unsubscribe link, a WhatsApp STOP reply or Meta's opt-out button, staff); both are audited. `UnsubscribeLink` is a signed, sign-in-free token per guest.
- **Campaigns:** `Campaign` (bilingual offer, segments or everyone who agreed, channel, optional reward) is queued by `RunCampaign`; `campaigns:send` runs every minute, sending at most `PER_MINUTE` messages per restaurant through `DeliverCampaignMessage`. Consent, quiet hours (`CrmSettings::quietUntil`), the daily restaurant limit and the per-guest cap (1 a day, 3 a week, across campaigns, under a lock) are checked at send time, never at scheduling. WhatsApp uses the approved `dtp_offer` template (`CampaignText::whatsappParameters`), then SMS. `AttributeCampaignOrder` credits a picked-up order to the campaign whose link it came through, otherwise to the latest message in the 7 days before; each order and each message counts once.
- **Tracked QR codes:** `QrCampaign` (placement, branch, lane, promo, dates) answers `/q/{code}` (`QrScanController`). `QrTracking::scan()` stores one scan per device (salted hash of IP and browser) per 30 minutes and flags crawlers and link previews; the redirect carries `source=qr` and the code, and `GuestPage::rememberSource()` marks the scan visited. `QrFunnel` counts scans → visits → orders (by `orders.source->campaign`) → revenue, with 30 days of history. `QrCodes::poster()` renders A5, A4 and a 5 × 5 cm sticker, each on one page.
- **Referrals:** `ReferralSettings` (`restaurants.settings.referral`: on/off, the two rewards from the catalog, the monthly cap) is live only with the Loyalty feature and both rewards active. `Referrals::codeFor()` gives each guest a permanent code; `/{restaurant}/invite/{code}` (`Customer\Invite`) remembers the invite in the session for 30 days, and `SignsInWithPhone` calls `Referrals::joined()` after every sign-in: own link (`self`) and an existing guest are rejected at once, otherwise a pending `Referral`. `RewardReferral` (on PickedUp, under a row lock) checks the device (`GuestDevice`: a first-party `dtp_device` cookie, stored as an HMAC on `customer_sessions` and the referral), the car plate (normalised, against the inviter's cars and past orders) and the monthly cap, then grants both rewards through `GrantReward` (source `referral`) or records the reason.
- **Owner UI:** "Growth" group: `CustomerResource` (guests and profile, `GuestProfile`), `CampaignResource`, `QrCampaignResource` (`qr-codes`), `ReferralResource` (list, totals and settings), `GuestSettings`. Policies over `GrowthPolicy`: `CustomerPolicy` (ViewCustomers; phones need ViewCustomerContacts), `CampaignPolicy`, `QrCampaignPolicy`, `ReferralPolicy` (ManageCampaigns). QR codes and referrals are never deleted, so their history stays.
- **Guest UI:** consent checkbox at checkout and in the account; `/{restaurant}/unsubscribe/{token}`; the invite card on the Rewards page and the invite page.
- **Demo data:** `DemoCrmSeeder` (guests with months of orders and points, a sent campaign with receipts and attributed orders, a QR sticker with a month of scans, two referrals); safe to run twice.

### 4.9 Ratings, support, birthday gifts and badges (Phase 7C)

- **Ratings:** `Feedback\Actions\RateOrder` is the only writer of `order_ratings` (one per order, unique; the owner of a picked-up order within 48 hours; tags kept only if they fit the stars, see `RatingTags`). 1-2 stars send `AlertKind::LowRating` through `StaffAlerts`. `AskForRating` (on PickedUp) queues `SendRatingReminder` 30 minutes later; it pushes only to subscribed guests who haven't rated. `RatingStats::for()` gives the average, distribution, tags and days for the Ratings page and the dashboard tile. `RatingPolicy` (ViewReports, read-only).
- **Support:** `SupportTicket` (number per restaurant from 1001, category, reported lines, status open → answered → resolved, outcome refund | reward) and `TicketMessage` (guest | staff, with the message delivery). Actions: `OpenTicket` (owner of a picked-up order within 7 days, one open ticket per order, order row locked, alerts `AlertKind::TicketOpened`), `GuestReply`, `StaffReply` (WhatsApp utility template `dtp_ticket_reply`: restaurant, number, reply ≤ 900 characters, order link; then SMS), `RefundTicket` (online payments only, through `RefundPayment`; needs RefundPayments), `RewardTicket` (`GrantReward` source `support`), `ResolveTicket` (optional note, outcome sent to the guest). Every action checks `support.handle`; `SupportTicketPolicy` and `SupportTicketResource::getEloquentQuery()` scope to the person's branches.
- **Birthday gifts:** `BirthdaySettings` (`restaurants.settings.birthday`), `SendBirthdayGifts::run()` (`loyalty:birthdays` daily 06:00 Doha): today + N days in the restaurant's time zone, `birthday_gifts` unique per guest and year plus a 365-day check, `GrantReward` source `birthday`; the message reuses the `dtp_offer` template and only goes to guests who accepted offers.
- **Badges:** `BadgeSettings` (`restaurants.settings.badges`, off by default), `Badge` (targets), `BadgeProgress` (worked out from picked-up orders; weeks Sunday-Saturday), `AwardBadges` (on PickedUp, and `check()` when the Rewards page opens) writes `customer_badges` once each (insert-or-ignore) and grants the badge's reward (source `badge`). The Rewards page celebrates badges whose `seen_at` is empty, then sets it.
- **Guest overlays** (sheets, celebrations) are moved to `<body>` with `@teleport('body')`: the guest shell's `<main>` is its own stacking layer (`relative z-10`) below the tab bar (`z-40`).

### 4.10 Menu themes

- **What a theme is:** `Themes\ThemeSpec` (mode light|dark, colours brand/accent/background/text, fonts heading/body as catalogue pairs `latin+arabic` or `brand:{id}`, corners soft|rounded|sharp, the `MenuLayout`, cover). Every value is validated; nothing typed by a person reaches CSS.
- **Library:** `menu_themes` (platform-level) with six built-ins from `ThemeCatalog::install()` (adds missing, never overwrites). `ivory-teal` is the classic look. Admin: `/admin/menu-themes` (`PlatformPermission::ManageThemes`); built-in or used templates are hidden, never deleted; editing a template bumps `MenuCache` for every restaurant using it.
- **A restaurant's theme:** `restaurants.menu_theme` = `{template, overrides}` (only what differs). `ThemeResolver::for()` (scoped) merges them; no saved theme means `ivory-teal` with the old `accent_color` and `menu_layout`, so existing restaurants look the same. New restaurants are stamped with the current default. `ThemeResolver::save()` also writes `accent_color` and `menu_layout` so posters and other readers stay in step.
- **Reaching guest pages:** `ThemeCss::for()` writes custom properties in the guest layout that override the tokens the views already use: `--brand`, `--color-on-brand` (text on brand surfaces), the `ink`/`ivory`/`brass` scales (OKLCH shades from `Palette`, ink mirrored for dark themes), `--color-white` (card surface, dark themes only), fonts (`--font-sans`, `--font-sans-ar`, `--font-display`, `--font-display-ar`) and `--radius-scale` (soft 0.6, rounded 1, sharp 0.2). Only what differs from the stylesheet is written; cached per restaurant under `MenuCache::version`. `--color-scrim` and `--color-paper` never change (photo scrims, shadows, text on photos).
- **Readability:** `Contrast::check()` (WCAG 2.2): text on background ≥ 4.5:1 and secondary text ≥ 3:1 are required; button text on brand below 4.5:1 is a warning.
- **Fonts:** `FontCatalog` (16 OFL fonts in `resources/fonts/guest-fonts.json`, copied to `public/fonts/guest/` by `npm run fonts`, part of build) with unicode ranges per script; a page loads only the faces it uses. Brand fonts: `BrandFont` (tenant, WOFF2 by signature, ≤ 1 MB, 4 per restaurant), family `brand-{id}`, the template's pair fills the script it doesn't cover.
- **Owner editor:** Menu design → Theme (`Livewire\Workspace\ThemeEditor`, `ManageMenu`): templates, colours with live contrast, fonts, logo, cover (`ProcessThemeCover`: WebP 1600/800, metadata stripped), corners, theme file export/import (`ThemeFile`: ≤ 20 KB JSON, `drive-thru-theme` v1, other restaurants' brand fonts dropped). Uploads share `UploadThrottle` (20/hour/person). Audit: `theme.saved|reset|imported`, `brand_font.uploaded|deleted`, `menu_theme.created|updated|default_changed|hidden`.
- **Preview:** `ThemePreview::put()` stores a draft for 30 minutes under a random token; `?theme_preview=` shows it only to its author on that restaurant, with `noindex`, `no-store`, a ribbon, and links out and forms switched off.


- **Sign-in lockout** (`LoginThrottle`): failures counted per email (limit 5) and per IP (limit 20) in a 15-minute window → 30-minute lock. Keys are HMAC hashes of the email/IP, never raw values. The custom `Filament\Auth\Login` refuses a locked principal before checking the password. Recording happens through Laravel's `Failed`/`Login` auth events, so every sign-in path is covered.
- A lock raises a `SecurityAlert` (masked email) and a bell notification for every super admin, each in their own language.
- 2FA: authenticator app with recovery codes (Filament MFA), secrets encrypted at rest. `SECURITY_REQUIRE_PLATFORM_MFA=true` forces it for platform staff (on in production).
- Devices & sessions page: list every signed-in browser, sign one out, or sign out all others (password confirmed).
- Production: HTTPS forced, stronger password rules (mixed case, numbers, breach check).
- Strict Eloquent outside production: lazy loading, missing attributes and silently discarded attributes throw.
- No third-party calls from the UI: fonts are self-hosted and avatars are generated locally (`InitialsAvatarProvider`).

## 6. Localization

- Arabic (default, RTL) and English (LTR). `config/locales.php` lists them.
- `SetLocale` resolves: `?lang=` → session → user preference → cookie → `Accept-Language` → default. It runs globally (so 404 pages are translated) and again in the web stack once the session exists.
- `/locale/{code}` switches, remembers on the user + cookie and returns to the same page.
- **Western digits everywhere.** `NormalizeDigits` converts Arabic-Indic and Persian digits in form posts. Filament text inputs (except passwords) normalize on dehydration. Display with `Digits::number()`.
- Arabic plurals use explicit ranges (`{1}`, `{2}`, `[3,10]`, `[11,*]`).
- `LocalizationTest` fails if any key exists in one language and not the other.

## 7. Design system

- Tokens: `resources/css/tokens.css` (color, type, radius, elevation, motion), shared by `resources/css/app.css` (website/customer) and `resources/css/filament/theme.css` (both panels).
- Moods: **Midnight & Ice** (dashboards: floating midnight rail, brass active state) and **Deep Teal & Brass on Ivory** (website/customer: editorial Fraunces headlines, double-bezel cards, pill buttons with nested icons).
- Fonts (self-hosted via fontsource): Geist (Latin UI), IBM Plex Sans Arabic (Arabic UI), Fraunces (Latin display), Alexandria (Arabic display).
- Motion: spring/expo easings, transform + opacity only, `prefers-reduced-motion` respected.
- Filament palettes are mirrored in `App\Support\Palette` (teal = primary, ink = gray, brass = warning).
- **Brand:** the platform is **ذوق / Dhawq**. `App\Support\Brand` gives the name (`name()` per locale, `full()` = `ذوق · Dhawq`, `latin()`, `markDataUri()` for PDFs); views and code never use `config('app.name')` or a literal, and `BrandNameTest` fails on the old name. The service "Drive-Thru" keeps its name. Language files spell the brand directly (Dhawq / ذوق).
- **Logo:** `x-brand.mark` (the letter ذ in brass on the deep-teal tile; `animated` makes its dot glow, `monochrome` draws it in `currentColor`; unique gradient id per render) and `x-brand.logo` (mark + ذوق + DHAWQ, page language first; the second name shows from `lg`). Master drawing `resources/brand/dhawq-mark.svg`; `python -I scripts/brand-assets.py` renders the favicon, app icons and the 1200×630 share image into `public/` (committed). PDFs embed `Brand::markDataUri()` (flat tile, explicit `fill="none"`: mPDF doesn't inherit fills and prints gradients near-black).
- **Test mode:** `restaurants.test_mode_started_at / test_mode_branch_id / test_mode_last_order_at` and `is_test` on `customers` and `orders`. `App\Domain\Testing\TestMode` starts, stops and resets (deletes test orders, then test guests; the database cascades remove their children). `test-mode:tick` (every minute, overlap lock 10 min) runs `TestModeRunner` per restaurant: under the restaurant row lock that `stop()` also takes, it places one order every `TestMode::EVERY_MINUTES` while the branch is open, through `PlaceOrder`, and `Stagehand` moves open test orders through `OrderDesk` as `Operator::testMode()` (system actor). `PlaceOrder` marks a test guest's order `is_test` before any event. Guards: `Messenger`, `WebPushSender`, `SendAcceptedOrdersToPos` + `PushOrderToPos`, `AutoPrintKitchenTicket`, `SendWebhooks` and the API orders controller skip test guests/orders. Products with a branch `daily_stock` are never ordered; `stop()` returns promotion/coupon uses. `is_test` is never mass-assignable. UI: `x-testing.ribbon`, `x-testing.tag`.
- **Live overview styles:** `restaurants.ops_board` (`OpsBoardStyle`: `classic`, `pass`) is set by the platform team on the client page in `/admin` (activity-logged with the restaurant). `OpsController::overview()` renders `ops.executive-board` (Classic) or `ops.pass-board`; same route and access (`ChannelAccess::restaurantDashboard`). The Pass board reads everything from `App\Domain\Ordering\PassSnapshot::of(Branch)` (a fixed number of queries): an order hangs once per station with only that station's unfinished items, "late" is the `BranchPulse` rule, items without a station (or at one the branch lacks) belong to the kitchen, an item is finished at its station's `done_at` or else the order's `ready_at`. "Start" only moves `received` orders, through `OrderDesk::advance()`. Styles in `resources/css/ops-pass.css`, receipt type is self-hosted Geist Mono, timers tick from server times on the shared Alpine clock (`passBoard` in `ops/partials/script.blade.php`).
- **Home hero:** `site.partials.hero`, one slide per service (headline, pitch, three points, "start free" that picks the service on the request form via `?service=` or the `pick-service` event, and the scene). `serviceShowcase` in `resources/js/showcase.js` plays each scene once per 9 s loop, pauses on hover, focus, a hidden tab or the pause button, follows reading direction for arrow keys and swipes, and does nothing by itself under reduced motion. Slide 1 is server-rendered; without JavaScript the tabs are `#hero-…` links shown with `:target`.

## 8. Quality gate (CI)

`.github/workflows/ci.yml` runs on every push and PR: Pint → Larastan level 8 → Pest. Local equivalents:

```
vendor/bin/pint --test
vendor/bin/phpstan analyse --memory-limit=2G
vendor/bin/pest
```

## 9. Environments

| | Local | Production |
|---|---|---|
| Database | SQLite (`database/database.sqlite`) | MySQL 8 |
| Cache / queue / session | database | Redis (+ Horizon) |
| Realtime | Reverb (installed, used from Phase 5) | Reverb behind a supervisor |
| Mail | log | real mailer |
| 2FA for platform staff | optional | required |
