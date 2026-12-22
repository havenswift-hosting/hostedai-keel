# hosted·ai for Keel

Sell GPU cloud teams on a [hosted·ai](https://hosted.ai) platform from [Keel](https://keellayer.com). A
Keel port of the hosted·ai WHMCS module
([hosted-ai/hostedai-whmcs](https://github.com/hosted-ai/hostedai-whmcs),
release 3.0.1), under the same MIT licence.

It comes in two parts, and you install both:

- `extensions/hostedai` is the provisioning module. It creates a hosted·ai team
  for each service, with the customer as its team administrator, and suspends,
  unsuspends, deletes and re-plans it. Customers sign in to hosted·ai with
  Keel's own control panel button, which asks hosted·ai for a one-time link.
- `addons/hostedai` holds the plans, bills what each team uses, and shows the
  team's resources, members and prepaid credit to the customer and to staff.

## Requirements

- Keel 1.7.3 or later.
- A hosted·ai platform and an API key for it.
- A Keel API key for the add-on (see Configure).

## Install

1. Copy `extensions/hostedai` into Keel's `extensions/` folder and
   `addons/hostedai` into Keel's `addons/` folder.
2. On **Add-ons**, switch on **hosted·ai billing**. This creates its tables.
3. On **Infrastructure, Servers and connections**, add a server with the module
   **hosted·ai**: the host name of your hosted·ai platform, its API key in the
   token field, and optionally the address your customers sign in on.
   Press **Test**: it reads your pricing policies.

Keel loads an extension or add-on folder only when it carries Keel's
signature, or on an installation with a developer licence.

## Configure

### The add-on's settings

- **Keel API key**: create one on **Settings, API keys** with the scopes
  `clients.view`, `credit.manage`, `invoices.view`, `invoices.issue`,
  `services.edit` and `services.suspend`. The add-on charges, credits and
  suspends only through Keel's REST API.
- **Keel API address**: leave empty unless Keel is reached at another address
  from the server itself. On an installation in Testing mode, add your own host
  to the permitted hosts.
- **Metered usage key**: the key of the metric that prices monthly usage (see
  below). The default is `hostedai`.

### Plans

A plan is what a product provisions. Add plans on the add-on's screen: a name,
a code, optionally the server it applies to, the five hosted·ai policies
(pricing, resource, service, instance type, image), the team colour, the
billing mode and, for prepaid, the minimum balance. The policy lists are read
from hosted·ai; if it cannot be reached, enter the policy ids by hand. Plans
use general policies only: hosted·ai gives every team its own bare metal
policies, which a plan does not change.

On the product, choose module **hosted·ai** and pick the plan as its package.
Changing a service to a product with another plan assigns that plan's policies
to the team.

## Billing modes

Each team is billed in the mode of its plan when it was created. Staff can
switch one team between modes on its page in the add-on, which starts the new
mode from the current hour or month.

### Monthly

On the first run of each month the add-on reads what the team cost last month
in hosted·ai (compute per instance, the monthly fee, GPU pools and cards,
shared storage and team-level use) and raises an invoice for it straight away,
through Keel's REST API, one line for each item. Every line names the month
the usage is for. The usage is not recorded as Keel metered usage, so it is
never added to Keel's month-end invoice as well, and a month is invoiced once
however often the run repeats.

Each unit of hosted·ai's currency is priced at the metric's price in the
customer's currency. Create the metric on **Infrastructure, Metered usage**
with the key above and a price per unit in each currency you bill in: 1.00
passes the cost through, and any other price is your margin or your exchange
rate. When the metric is missing, switched off or has no price in the
customer's currency, nothing is invoiced, the problem is shown on the service,
and the month is tried again on the next run. Overdue invoices are chased,
suspended and terminated by Keel's own overdue steps on the product.

### Prepaid

Each hour the add-on reads what the team cost in the previous clock hour. If
the customer's Keel credit covers it, it raises an invoice for the hour and
pays it from credit. If it does not, nothing is invoiced and the service is
suspended. It is also suspended when credit falls to the plan's minimum.

Hours are charged in whole cents (pence, and so on), and the fraction left
over is carried into the next hour, so over time the customer pays what
hosted·ai charged. An hour that costs less than a cent is
carried until the hours add up to one. The carried fraction is kept for each
team and is never more than a cent. When a team is deleted its carried
fraction is dropped, not charged.

Customers top up with Keel's **Add funds** on their billing page. A service the
add-on suspended for its balance is brought back once credit is above the
minimum: usually as soon as the payment is recorded, and otherwise within
five minutes. A
service suspended by staff or by an overdue invoice is never brought back by a
top-up.

Keel's own low-balance notices warn the customer before credit runs out: set
a default threshold in Keel's collections settings, and customers can set
their own on their billing page.

hosted·ai must bill in the customer's currency. When it does not, the add-on
charges nothing and shows the problem on the service.

### At termination

When a service is terminated, for any reason, the add-on bills the usage not
yet billed, up to the minute of termination, before the hosted·ai team is
deleted. A monthly team gets an invoice for the month so far, and for last
month when it has not been invoiced yet, each line naming its period. A
prepaid team is charged for the hour so far, and for the hour before when it
has not been charged yet, from credit, or by an unpaid invoice when credit
does not cover it. When hosted·ai's billing cannot be read or Keel does not
raise the invoice, the team is not deleted, the error is shown on the service,
and the termination is tried again.

## What runs when

The add-on's work runs in Keel's five-minute add-on schedule: hourly prepaid
charges, the monthly usage, bringing back topped-up services, and removing
hosted·ai teams that a refused order left behind. Each hour and each month is
charged once, however often it runs.

## When an email already has a hosted·ai account

hosted·ai adds an existing user with the same email to a new team. So that
nobody can order with somebody else's email and sign in as them, the module
refuses the order and removes the new team unless the customer has proved the
address is theirs: an earlier service bound them to the same hosted·ai user on
that server, or their Keel login email is verified. A team that cannot be
removed at once is retried on every run.

## Differences from the WHMCS module

- The suspension and termination days for an unpaid monthly usage invoice
  come from the product's overdue steps.
- A prepaid hour's fraction of a cent is carried into the next hour rather
  than rounded.
- Usage up to termination is billed when the service is terminated. The WHMCS
  module does not bill it.
- Low-balance warnings are Keel's own notices.
- There is no automatic top-up invoice and no initial wallet credit: Keel's
  REST API cannot raise an Add funds invoice, and credit added through it is
  recorded as money received. Customers add funds themselves, and staff can add
  credit by hand.
- Customers sign in with Keel's panel button. There is no separate login URL
  per product; set the sign-in address on the server.

## Upgrading

Replace both folders with the new release, then switch the add-on off and on
again on **Add-ons**. Switching it on creates any table or column a release
adds; existing tables and data are kept. Release 1.1.0 adds a column for the
carried fraction of a cent, and prepaid billing reports an error on each team
until the add-on has been switched on again. Release 1.1.1 adds a column for
billing at termination, and terminations report an error until the add-on has
been switched on again.

## Tests

The tests run inside a Keel source tree with its Composer packages installed,
against faked hosted·ai responses:

```sh
sh tests/run-in-keel.sh /path/to/keel
```

## Licence

MIT. See [LICENSE](LICENSE).
