=== Kapatagan Image Optimizer ===
Contributors: kapatagandev
Donate link: https://buymeacoffee.com/pinoygaming
Tags: image optimization, webp, avif, compress images, performance
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.0.6
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Makes your images smaller with WebP and AVIF, using your own server. Everything is free and unlocked, and your images never leave your site.

== Description ==

Kapatagan Image Optimizer converts your images on your own server. There is no cloud service, no account, no API key and no paid tier, so nothing is locked: AVIF is included.

It adapts to your hosting. It checks what your server can do (GD or Imagick, memory, time limits, how busy it is), runs a short speed test, and picks a pace (Gentle, Standard or Turbo) so your site stays fast for visitors while it works.

**What it does:**

Optimizes JPEG and PNG images. Other formats in the Media Library (GIF, SVG, WebP, AVIF) are left alone.

* Checks what your server can do with images, in plain words, and picks a pace (Gentle, Standard or Turbo) so your visitors don't notice the work.
* Speed test with a generated test picture, then sets picture quality on your server against a fixed visual target (a PSNR score on brightness), so quality stays consistent across your images. It is a measurement, not a guarantee for every photo.
* New uploads are re-saved smaller under the same file name (so every link keeps working), with WebP copies, plus AVIF where it's worth it.
* Keeps a backup of each original (on by default), with "Restore original" in the Media Library.
* Checks free disk space before writing, and pauses before your disk gets full.
* "Optimize now" for any image in the Media Library.
* Waits on standby when another image optimizer is active, so nothing is compressed twice.
* Takes stock of your whole library, a little at a time, and counts images whose file is missing.
* Optimizes your existing library in bulk: newest images first, with progress, time left, Pause and Resume. It keeps going in the background and takes a break when your server gets busy.
* Optional hours (for example, only at night), an optional limit on the space copies and backups may use, and one email to you if it pauses for disk space.
* Watches free disk space and pauses before it runs out. On shared hosting, where the plan's limit can't be seen, it suggests a space limit you can set in Settings.
* Shows the main image's own numbers in the Media Library, next to the total for all sizes.

* Serves the WebP/AVIF copies to visitors with `<picture>` tags, which are safe with Cloudflare and page caches. A page check shows what visitors get. A copy is only used when it is newer than its JPEG or PNG and is not on the list of copies that couldn't be deleted. Images in symlinked folders inside uploads are served as JPEG/PNG.
* Deletes backups after the number of days you choose, or all at once; and can restore your whole library.
* Savings report: how much smaller your images are, and how much less a visitor's browser downloads.

== Installation ==

1. Upload the plugin and activate it.
2. Open **Image Optimizer → Overview**. The library check starts by itself.
3. Open **Image Optimizer → Your server** and run the speed test.
4. Open **Image Optimizer → Optimize library** and press Start optimizing.

== Frequently Asked Questions ==

= Does it change my images? =

Yes: images are re-saved smaller under the same name, only when they get at least 10% smaller. With backups on (the default), every original is kept in a private folder inside uploads/kapatagan-image-optimizer (its name is random, so backups can't be guessed from an image's address) and can be put back with "Restore original".

= Will my links break? =

No. File names and addresses stay the same. WebP/AVIF copies are added next to the originals (photo.jpg.webp).

= Do I need Imagick or a better server? =

No. It works with what your server already has. The "Your server" screen shows optional changes that would make it faster.

= Does it run programs on my server? =

No. Images are processed only with PHP's own GD or Imagick extensions. Nothing is downloaded, bundled or run.

= What happens if something goes wrong while an image is being optimized? =

The original is never overwritten unless its backup was saved and checked first (by fingerprint). If the file changes during the work, or another task takes over, the work stops and nothing is overwritten. "Restore original" only puts back a backup that matches.

= Can WebP/AVIF copies of an old picture be shown after I replace an image? =

In picture mode, no: a copy is only used when it is newer than its JPEG or PNG and is not on the plugin's list of copies that must not be served. If the plugin can't protect a copy, it stops serving copies until a full check of the uploads folder finds nothing unsafe. Images in symlinked folders inside uploads are always served as JPEG/PNG.

= What happens when I uninstall it? =

Your images stay as they are, and copies already made stay in place. If you turn on "Also delete everything Kapatagan Image Optimizer saved" in Settings, the plugin's settings, records and scheduled tasks are removed. The backups folder (the backups-… folder in uploads/kapatagan-image-optimizer) is never deleted automatically, because it may hold the only copy of your original photos. Delete it yourself once you no longer need it.

= Does it work on Nginx? =

Yes, with picture tags (the default). Settings checks whether your backups folder can be read from the web and shows a rule for your host if it can.

== Screenshots ==

1. Overview: what you saved, and what visitors download now.
2. Optimize library: your whole library in the background, with Pause and Restore all.
3. Your server: what your hosting can do, in plain words, plus a speed test.
4. Media Library: each image's savings, its backup, and Restore original.

== External services ==

This plugin does not connect to any outside service.

== Support ==

Enjoying Kapatagan Image Optimizer? It's free, with no paid version and no ads. If it helps your site, you can buy us a coffee. It keeps the updates coming!

Need help or found a problem? https://kapatagan.dev · support@kapatagan.dev

== Changelog ==

= 1.0.6 =
* First public release.
* Optimizes JPEG and PNG on your own server, with WebP and AVIF copies; no cloud service, account or paid tier.
* Checks your server, runs a speed test, and picks a pace; optimizes new uploads and your whole library in the background.
* Keeps checked backups of originals (SHA-256 fingerprints) in a private folder with a random name, with Restore original and Restore all.
* Serves copies with picture tags. A copy it can't verify is never served.
* Watches disk space, and pauses before it runs out.
* Development versions 0.1 to 1.0.5 were tested on three live sites and through several independent code audits before this release.

== Upgrade Notice ==

= 1.0.6 =
First public release.
