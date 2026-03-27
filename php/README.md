# SealLayer PHP SDK

```php
<?php
use SealLayer\SealLayerClient;

$client = new SealLayerClient("https://api.seallayer.com");
$result = $client->sealFile("document.pdf", ["wait" => true]);
print_r($result);
```

