# OpenSwoole WebSocket host

Run the worker with PHP 8.3 or later and OpenSwoole 26.11.1. Give the worker its own PHP CLI configuration. Enable V8Js only in the HTTP process that renders the frontend.

On Debian with PHP 8.4, loading V8Js and OpenSwoole into the same process bound OpenSwoole's HTTP parser callbacks to symbols from V8Js's libnode. The worker received empty HTTP headers and answered a valid WebSocket upgrade with HTTP 404. The host checks for V8Js at startup and reports the configuration error before opening the listener.

The repository's [realtime runtime image](../../../tests/docker/Realtime.Dockerfile) provides the worker's PHP configuration. The [live game example](../../../examples/live-game) runs the worker with the command below.

~~~sh
php examples/live-game/console.php serve:ws
~~~
