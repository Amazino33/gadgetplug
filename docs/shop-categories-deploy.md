# Categories per shop: deploy notes

Brought over from Bizac.

## What changes for people

- Each shop sees only its own categories: product form, quick form, Products
  list, import, purchases, Restock, Sales & Profit, the shop's storefront.
- New **Products › Categories** screen in each shop: add, rename, reorder,
  hide, one level of sub-categories, delete (asks where to move the products).
- New **Reports › By category** page and a "By category" card on the Reports
  hub: sales, share, cost, profit, margin, units and stock value per category,
  sub-categories rolled up, tap a category to see its products.
- The website, the social feed and affiliate rates keep using the shared list
  (now called market categories), managed in the admin panel. In each shop,
  "Shoppers find it under" on a category chooses where its products appear on
  the website, without changing the shop's own name for it.

## Steps on the server

1. Deploy the code as usual (`deploy.sh`), which runs `php artisan migrate --force`.
   The migration only adds columns and copies each product's category into
   `products.market_category_id`. Nothing visible changes yet.
2. Preview the split (writes nothing):

   ```
   php artisan categories:split-per-shop
   ```

   Read the table: categories made and products moved per shop.
3. If it looks right, run it for real:

   ```
   php artisan categories:split-per-shop --force
   ```

   It ends with "Every product is on a category its own shop owns." It is safe
   to run again; a second run changes nothing. One shop only: `--vendor=ID`.
4. Clear caches: `php artisan optimize:clear`.
5. Check one shop's product form and Products › Categories, and a category on the website.

## Undo

```
php artisan categories:split-per-shop --undo --force
```

Moves products back onto the shared categories and removes copies left empty.
Categories a shop created itself after the split stay. 

## Timing

On a copy of the 5,257-product test database the real split took about
4 seconds. Run it outside trading hours anyway: tills fetch "what changed"
and will pick up every product once.
