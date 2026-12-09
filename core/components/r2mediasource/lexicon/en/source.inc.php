<?php
/**
 * R2MediaSource English lexicon: media source type, properties and errors.
 */

$_lang['r2mediasource.source_type'] = 'Cloudflare R2';
$_lang['r2mediasource.source_type_desc'] = 'Navigates a public Cloudflare R2 bucket, served from a custom domain.';

// Properties
$_lang['r2mediasource.prop.account_id_desc'] = 'Your Cloudflare account ID: 32 hexadecimal characters, shown on the R2 overview page in the Cloudflare dashboard.';
$_lang['r2mediasource.prop.access_key_id_desc'] = 'Access Key ID of an R2 API token for this media source only. Leave it and the secret empty to use the token from the r2mediasource system settings instead.';
$_lang['r2mediasource.prop.secret_access_key_desc'] = 'Secret Access Key of the same token. Once saved it shows as ******** and is never sent to the browser again: leave ******** to keep it, type a new one to replace it, or clear it to remove it.';
$_lang['r2mediasource.prop.jurisdiction_desc'] = 'The jurisdiction the bucket was created in. This selects the R2 API endpoint. Choose EU or FedRAMP only if the bucket was created with that jurisdiction.';
$_lang['r2mediasource.jurisdiction.default'] = 'Default';
$_lang['r2mediasource.jurisdiction.eu'] = 'European Union (EU)';
$_lang['r2mediasource.jurisdiction.fedramp'] = 'FedRAMP';
$_lang['r2mediasource.prop.bucket_desc'] = 'The R2 bucket name.';
$_lang['r2mediasource.prop.bucket_access_desc'] = 'Public: files are served from the public URL (a custom domain). Private: the bucket has no public access; the manager shows files through links that expire (signed_url_ttl), and templates and TVs do not output links to them. Leave public_url empty for a private bucket.';
$_lang['r2mediasource.bucket_access.public'] = 'Public (custom domain)';
$_lang['r2mediasource.bucket_access.private'] = 'Private (manager only)';
$_lang['r2mediasource.prop.signed_url_ttl_desc'] = 'Private buckets: seconds the manager\'s file links stay valid (60 to 604800, i.e. 7 days). Links are reused for half this time so the browser can cache thumbnails.';
$_lang['r2mediasource.prop.snippet_access_desc'] = 'Private buckets: let the r2Url and r2List snippets link to this source\'s files with expiring links. Off by default, because anyone who can edit a resource can place a snippet tag. Public buckets are always available to the snippets.';
$_lang['r2mediasource.prop.private_thumb_max_mb_desc'] = 'Private buckets cannot use resized previews, so thumbnails load the original. Images larger than this many megabytes show a file icon instead (0: never show image thumbnails).';
$_lang['r2mediasource.prop.prefix_desc'] = 'Optional folder inside the bucket to use as the root of this media source, e.g. "site/uploads". Users of this media source cannot see or change anything outside it. Leave empty to use the whole bucket.';
$_lang['r2mediasource.prop.public_url_desc'] = 'The https URL the bucket is publicly served from, e.g. "https://media.example.com/". Use a custom domain connected to the bucket: r2.dev URLs are rate-limited and not meant for production. Do not include the prefix: it is added automatically.';
$_lang['r2mediasource.prop.image_transform_desc'] = 'Show manager thumbnails and previews resized by Cloudflare Image Transformations (/cdn-cgi/image/ on the public URL), so the manager does not download full-size images. Needs a custom domain on a Cloudflare zone with Image Transformations turned on; r2.dev URLs cannot be used. Cloudflare counts each image and size as a unique transformation (5,000 a month free, then billed).';
$_lang['r2mediasource.prop.listing_cache_ttl_desc'] = 'Seconds to keep folder listings (0 to 3600; 0 turns the cache off). Any change made through an R2 media source on this bucket clears them at once. Changes made by other tools (the Cloudflare dashboard, rclone, scripts) show after this time, or after Clear Cache; use 0 if they must show immediately.';
$_lang['r2mediasource.prop.upload_max_mb_desc'] = 'Largest upload in megabytes for this source (decimals allowed, e.g. 0.5). Empty: the upload_maxsize system setting. It replaces that setting for this source, higher or lower; uploads in the manager can still not exceed upload_maxsize, which the upload dialog checks, so a higher value only helps uploads through the PHP API.';
$_lang['r2mediasource.prop.multipart_threshold_desc'] = 'Uploads larger than this many megabytes (minimum 5) are sent in parts, three at a time, each retried on its own. A failed upload is cancelled so no parts are left behind.';
$_lang['r2mediasource.prop.max_rename_objects_desc'] = 'R2 has no real folders, so renaming or moving a folder copies every file in it, and deleting one deletes every file in it. Folders with more files than this are refused before anything is changed.';
$_lang['r2mediasource.prop.attachment_extensions_desc'] = 'Comma-separated file extensions served with "Content-Disposition: attachment", so opening them directly downloads them instead of running them in the browser. This protects against script in uploaded HTML or SVG files. Images still display normally in img tags.';

// Errors
$_lang['r2mediasource.err_account_id'] = 'The Cloudflare account ID must be 32 hexadecimal characters.';
$_lang['r2mediasource.err_jurisdiction'] = 'Unknown jurisdiction. Choose Default, EU or FedRAMP.';
$_lang['r2mediasource.err_bucket'] = 'The bucket name must be 3 to 63 lower-case letters, digits or hyphens, starting and ending with a letter or digit.';
$_lang['r2mediasource.err_prefix'] = 'The prefix may not contain "." or ".." folders, backslashes, control characters or leading/trailing spaces in a folder name, and must be at most 512 bytes.';
$_lang['r2mediasource.err_public_url'] = 'The public URL must be an https URL with a domain name and no query string, e.g. "https://media.example.com/".';
$_lang['r2mediasource.err_listing_cache_ttl'] = 'The listing cache time must be a whole number of seconds from 0 to 3600.';
$_lang['r2mediasource.err_upload_max_mb'] = 'The upload size limit must be empty or a number of megabytes greater than 0 (decimals allowed), up to R2\'s largest object.';
$_lang['r2mediasource.err_multipart_threshold'] = 'The multipart threshold must be a whole number of megabytes, at least 5.';
$_lang['r2mediasource.err_max_rename_objects'] = 'The folder operation limit must be a whole number, at least 1.';
$_lang['r2mediasource.err_credentials'] = 'No usable R2 API token: enter the Access Key ID and Secret Access Key in this media source\'s properties or in the r2mediasource system settings, or provide them in core/config/r2mediasource.config.php or the R2_ACCESS_KEY_ID and R2_SECRET_ACCESS_KEY environment variables.';
$_lang['r2mediasource.err_token_incomplete'] = 'Enter both the Access Key ID and the Secret Access Key, or leave both empty to use the token from the system settings.';
$_lang['r2mediasource.err_request'] = 'The request to Cloudflare R2 failed. The MODX error log has the details.';
$_lang['r2mediasource.err_name'] = 'Names cannot be empty, "." or "..", start or end with a space, or contain / \\ \' " < > ` or control characters.';
$_lang['r2mediasource.err_too_many_objects'] = 'This folder holds more than [[+max]] files. R2 has no real folders, so this would mean changing every file one by one; nothing was changed. The limit is the media source\'s "max_rename_objects" property.';
$_lang['r2mediasource.err_partially_moved'] = 'Everything was copied to the new location, but some originals could not be deleted, so both now exist. Delete the old folder once you have checked the new one. The MODX error log has the details.';
$_lang['r2mediasource.err_into_itself'] = 'A folder cannot be moved into itself.';
$_lang['r2mediasource.err_bucket_access'] = 'Choose Public or Private for the bucket access.';
$_lang['r2mediasource.err_public_url_private'] = 'A private bucket has no public URL: leave public_url empty, or set the bucket access to Public.';
$_lang['r2mediasource.err_image_transform_private'] = 'Image transformations need a public URL, so they cannot be used with a private bucket. Turn image_transform off.';
$_lang['r2mediasource.err_signed_url_ttl'] = 'The link lifetime must be between 60 and 604800 seconds (7 days).';
$_lang['r2mediasource.err_private_thumb_max_mb'] = 'The thumbnail size limit must be a whole number of megabytes from 0 to 1024.';
$_lang['r2mediasource.err_image_transform_r2dev'] = 'Image transformations need a custom domain on a Cloudflare zone: they do not work on r2.dev URLs. Connect a custom domain to the bucket and use it as the public URL, or turn image_transform off.';
$_lang['r2mediasource.err_content_mismatch'] = '"[[+name]]" is not a valid .[[+ext]] file: its contents do not match its extension. Save it in its real format, or give it the right extension.';
$_lang['r2mediasource.err_visibility'] = 'R2 has no per-file visibility: access is set for the whole bucket.';
$_lang['r2mediasource.err_too_large'] = 'This file is larger than [[+max]] MB and cannot be opened in the manager. Use "Open File" to view it from its public URL.';
