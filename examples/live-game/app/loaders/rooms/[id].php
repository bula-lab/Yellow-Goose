<?php
return static fn ($request, $params, $site) => $site->room($request, $params['id']);
