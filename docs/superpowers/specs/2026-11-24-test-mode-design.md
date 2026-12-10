# Test mode: an automatic test order every 5 minutes

Status: revised 2026-12-10 from the owner's direction (supersedes the 2026-11-24 draft).

## 1. Purpose

The platform team switches **test mode** on for one client restaurant. From then on, every 5 minutes while the branch is open, a test guest places a Drive-Thru order that goes through **every step of the real flow**, from order to handover at the window. Completed test orders are **recorded in the day like real ones** (today's sales and orders, payment collected, order history), so the owner sees the whole system working. Switching test mode **off resets the restaurant**: every test order, test guest and everything they produced is deleted, and the day's figures return to real activity only.

## 2. Decisions

| Question | Decision |
|---|---|
| Who switches it | Platform team, on the client page in `/admin` (Test mode card: On / Off). Audit entry for both |
| Where | One branch of the restaurant (chosen when switching on; the first branch by default) |
| Pace | **One new order every 5 minutes**, only while the branch is open; outside hours it waits, no catch-up burst |
| Duration | Until the platform team switches it off |
| The flow | Placed → Received → Preparing → Ready → car arrives → payment collected at the window → **Picked up**, each step through the real order desk and state machine |
| Staff | Staff may act on a test order at any time; the automation only moves an order that nobody touched for its step's time |
| Recording | Test orders count in **today's figures** (dashboard sales today, Overview / Pass board, TV, order history, payments collected) and will appear in the daily statement when Reports are built, each tagged **TEST** |
| Switching off | Stops the automation and **deletes all test data** of that restaurant (orders, items, history, payments, guests, loyalty movements, ratings); real data untouched. The admin confirms with the counts shown |
| Safety | Nothing leaves the system for test guests (no WhatsApp, SMS, email, push); webhooks and the public API skip test orders. (Billing is per service, not per order, so test orders cannot change a bill.) |

## 3. One test order, step by step

All times from the moment the order is placed (t). Each step happens only if the order is still in the previous step (staff may have moved it already).

| t | Step | How |
|---|---|---|
| 0 | Order placed and received | `PlaceOrder` for a test guest: 1–3 available menu items with valid option choices, Pay at pickup, a car (colour, make, plate) |
| +1 min | Preparing | `OrderDesk::advance()` as the **Test mode** operator (system actor) |
| + prep time (branch average, 5–8 min) | Ready | `OrderDesk::advance()` |
| +1 min after ready | Car arrives | `OrderDesk::markArrived()` |
| +1 min after arrival | Payment collected, handed over | `OrderDesk::collectPayment(cash)` then `OrderDesk::complete()` |
| sometimes | Rating 4–5 stars | on 1 order in 3, after pickup |

A full order takes about 10 minutes, so two or three test orders are usually on the screens at once. Loyalty points and stamps follow the restaurant's real programmes because the real actions run.

## 4. Test guests

A pool of 12 guests per restaurant ("Test · Noora", "Test · Faisal", …), Arabic and English names, phone numbers in a range that cannot exist in Qatar (`+974 1000 xxxx`), no consent to offers. They are reused, so they build a small order history and loyalty balance while test mode runs.

## 5. Data

- `restaurants.test_mode_started_at`, `test_mode_branch_id`, `test_mode_last_order_at` (nullable; on when `test_mode_started_at` is set).
- `customers.is_test`, `orders.is_test` (default false). Everything else of a test order is found through the order or the test guest.
- **Reset on off**, in one transaction per batch, children first: ratings, loyalty ledger and stamp entries of test guests, payments, status history, items, orders, wallet rewards, stamp cards, test guests; then the three restaurant columns are cleared. Real rows are never touched (every delete is scoped by restaurant and `is_test`).

## 6. Engine

- Scheduler entry `test-mode:tick` every minute (`withoutOverlapping`, `onOneServer`). For each restaurant with test mode on: if its branch is open and 5 minutes passed since `test_mode_last_order_at`, place one test order; then move every test order that is due for its next step.
- The **Test mode operator** (`Operator::testMode($restaurantId)`, actor type `system`) carries only the kitchen, pickup and payment permissions and only for that restaurant.
- Any failure is logged and skipped for that order; the tick never stops the restaurant's real work.

## 7. Guards (nothing leaves the system)

- `Messenger`, mail and web push: skip test guests at one choke point.
- Webhooks and the public API: skip test orders.
- An architecture test fails if these guards are bypassed.

## 8. What people see

- **Admin client page:** Test mode card: Off → branch picker + "Start test mode (a test order every 5 minutes)"; On → started at, branch, test orders so far, "Stop and delete test data" with a confirmation listing what will be deleted.
- **Workspace and every operations screen:** a slim amber ribbon: "Test mode is on · a test order every 5 minutes · tagged TEST".
- **Tickets, order lists, guest pages:** a TEST tag on every test order and test guest.
- Arabic and English everywhere.

## 9. Tests

- Start/stop with audit; stop deletes every test row and no real row (seeded real orders, guests, loyalty, payments survive); cross-tenant isolation.
- Tick: one order per 5 minutes while open, none while closed, no catch-up burst; each step at its time through the real actions (status history shows the system actor); staff action first → the automation does not repeat or skip a step.
- Recorded: a completed test order counts in today's sales on the dashboard and boards.
- Guards: no message, mail, push or webhook for test guests/orders; the public API does not list them.
- Browser: Tea Time-like local restaurant, test mode on, orders moving across kitchen, window and Pass board in Arabic and English; switching off empties them.

## 10. Out of scope

Ready Call and Rewards simulations (they still react to test orders through the real loyalty flow), several branches at once, and the daily statement page itself (Reports phase).
