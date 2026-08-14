# Gravity Forms XML Submissions

Version 1.0.0

Creates configurable UTF-8 XML attachments from Gravity Forms submissions.

## Requirements

- WordPress 6.5 or later
- PHP 7.4 or later with the DOM extension
- Gravity Forms

## Configuration

1. Open **Forms > XML Submissions** in WordPress.
2. Enable XML attachments for each required form.
3. Select the notifications that should receive an attachment.
4. Set the XML root element.
5. Add mappings for form fields, fixed text, entry details or generated references.
6. Save the settings.

The plugin creates each XML attachment in a temporary directory, adds it only to the selected notifications and removes it after the request completes.

Created by [nought.digital](https://nought.digital/).