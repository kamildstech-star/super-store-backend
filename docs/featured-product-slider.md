# Featured product slider

After the coordinated backend, POS and POS-Store changes have been reviewed, run
`php artisan migrate` on Laravel to add `store_featured_slides`. This is additive:
no seed, no edits to existing catalog products, no changes to stock or checkout.

In **POS → Settings → Featured Product Slider**, add a display name, a product
photo and a position (lower numbers come first), then enable the slide. Equal
positions display in creation order. Inactive slides are visible only to signed-in
POS staff. Up to 12 slides can be saved, active or inactive. Photos must be JPEG,
PNG or WebP, up to 2 MiB and 2400 × 2400 pixels. Use product-only images intended
for public display; avoid anything private or identifying in images or their metadata.

This is homepage content, not a catalog listing: its display names and photos
are managed independently and do not affect price or availability. The homepage
shows one enabled slide at a time below the hero and hides the section when no
slides are enabled. Photos are stored in the SQL table with their slide, so an
isolated restore check should include an active slide name and its photo.
