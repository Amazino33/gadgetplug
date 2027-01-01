# Fixing pack prices saved as a cost per piece

## The problem

GadgetPlug keeps cost per **piece** (the base unit). Some deliveries were saved with a
**pack** price in the piece field. For example, Beta Malt 33cl has a batch at
₦11,000 a bottle when ₦11,000 is roughly what a pack of 24 costs.

Each pack sold from that batch then books 24 × ₦11,000 = ₦264,000 of cost. The
Sales & Profit report shows a ₦251,500 loss on a ₦12,500 sale that really made
a profit.

Correcting the product's cost price does not fix this. A sale keeps the cost of
the delivery batch its goods came from, and the wrong batch is still on record.

The product forms and the Purchases terminal now warn about pack costs, so new
mistakes are caught. This command cleans up what was saved before those warnings.

## What the command does

`php artisan stock:fix-pack-costs --vendor=ID`

1. **Finds wrong batches.** A batch is corrected when its cost per piece is at
   least twice the piece's selling price (`--min-ratio`). It is divided by the
   pack it most likely belongs to: the cheapest pack that sells for at least
   that cost, otherwise the biggest. This is the same guess the product form's
   warning shows.
2. **Leaves unclear ones for a person.** A batch that is dearer than the selling
   price but not by that much, or that no pack brings under the selling price,
   is listed as **Check by hand** and left as it is.
3. **Fixes the product's cost price** by the same rule.
4. **Re-costs the sales.** For each branch with a corrected batch, every stock
   movement out is replayed through the batches oldest first, the same way the
   till drew them. The replay is used only if, with the old costs, it gives back
   every cost on record. The new costs then go to:
   - each stock movement
   - the till sale line (line cost and profit)
   - the online order line
   - the picker's line and the sale that settled it
5. **Catches other dear lines.** Sale lines costed some other way (product cost ×
   quantity, purchase history) get the same pack rule against what they sold
   for. So do lines in a branch whose replay did not match.

Refunds and the Financial Report read the corrected line costs, so they follow
automatically. Stock value follows the corrected batches.

Purchase records and supplier balances are **not** changed. If a purchase total
was wrong too, correct it with the supplier separately; the list shows which
purchase each batch came from.

## Running it on the live site

```bash
cd /home/selumcom/domains/bizac.selum.com.ng/bizac   # after ./deploy.sh has pulled this change

# 1. Back up the tables it can change.
mysqldump -u USER -p DBNAME stock_cost_layers inventory_ledgers pos_sale_items \
  order_items picking_items products > ~/before-pack-cost-fix-$(date +%F).sql

# 2. See the plan. Nothing changes.
php artisan stock:fix-pack-costs --vendor=6

# Optional: try one product first.
php artisan stock:fix-pack-costs --vendor=6 --product=641
```

Read the list. Each batch line shows the branch, where it came from, the date,
the old cost → the new cost, and the pack used. The full list, with the old
figures, is also saved as a CSV in `storage/app/pack-cost-fixes/`.

- A wrong guess: give the right cost, `--set=BATCH_ID=COST` (repeatable).
- A batch that is right as it is: `--skip=BATCH_ID` (repeatable).
- A "Check by hand" batch you know the cost of: `--set=BATCH_ID=COST`.
- Many products already corrected on the product form: `--use-cost-price`.
  A batch, or a sale line, dearer than one piece sells for takes the cost
  price the product shows now, when that cost is below the selling price. A
  cost price that is still too high is ignored. `--set` still wins.

```bash
# 3. Make the changes (asks to confirm).
php artisan stock:fix-pack-costs --vendor=6 --set=812=500 --skip=903 --apply
```

It plans each product again under the same lock the till uses, so a sale made
while it runs is costed too. Running it a second time finds nothing left to do.

## Afterwards

Open Reports → Sales & Profit. The loss lines from pack costs should be gone.
Any that remain are listed in the command's notes or the "Check by hand" rows.
