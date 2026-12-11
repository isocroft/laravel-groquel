<?php

return [
    "handler" => [
      "cache" => [
        "ttl" => 2300
      ]
    ],
    "tasks" => [
      "idempotencyKeysTableName" => "",
      "reconciliationWaitMilliseconds" => 50_000
    ]
];

?>
