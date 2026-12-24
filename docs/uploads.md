# Uploads

`Noirapi\Helpers\FileUpload` checks one file of a form:

```php
use Noirapi\Exceptions\FileUploadValidation;
use Noirapi\Helpers\FileUpload;

try {
    $upload = FileUpload::validate($this->request->files['photo'] ?? []);
    $upload->allowedContentType('image/jpeg')->allowedContentType('image/png')->allowedContentType('image/webp')
        ->max(5 * 1024 * 1024)
        ->maxDimension(6000, 6000)
        ->process();
} catch (FileUploadValidation $e) {
    // $e->getMessage()
}

$name = $upload->safeName();                    // 9f86d081884c7d65….jpg
$upload->moveTo(Config::getRoot() . '/data/photos/' . $name);
```

- **Store the file under `safeName()`**: random, with the extension of the type its content has. `getFileName()` is what the
  browser sent. A file can begin like a GIF and go on as PHP, and named `shell.php` in a folder the web server runs PHP
  in, it runs. Keep the browser's name in the database if people should see it.
- **Store it outside `htdocs/`** and send it with `Response::sendFile()` from an action that checks who asks. If it has to be
  in `htdocs/`, turn PHP off for that folder in the web server.
- **Types come from the content** (finfo), never from the browser. `image/*` accepts every image but SVG, which can hold
  scripts: name `image/svg+xml` only when you serve it as a download or with a CSP that has no scripts.
- **Re-encode photos** (GD, Imagick) where you can. That removes whatever was hidden in them, and the place they were taken.
