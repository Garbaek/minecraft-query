# minecraft-query

This PHP script queries a Minecraft server using the Query protocol (UDP) to retrieve live server information. It shows the message of the day, version, server software, map, player count and the names of everyone online.

It is a single file with no dependencies.

## Setup

1. Turn on Query in the Minecraft server's `server.properties`, then restart the server:

   ```properties
   enable-query=true
   query.port=25565
   ```

2. Set `SERVER_HOST` and `SERVER_PORT` at the top of `minecraft-query.php`. The port is `query.port`, which can differ from the port players connect to.
3. Upload `minecraft-query.php` to your web server and open it in a browser.

If Minecraft runs on another machine than the web server, its firewall must allow **UDP** on the query port. Only the web server needs access, so you can keep the port closed to everyone else.

## Command line

```bash
php minecraft-query.php play.example.com 25565
```

Without arguments it uses the server set in the file. The exit code is 1 if the server doesn't answer.

## Settings

| Setting | Default | |
|---|---|---|
| `SERVER_HOST` | `127.0.0.1` | Host name or IP address of the Minecraft server |
| `SERVER_PORT` | `25565` | `query.port` in `server.properties` |
| `TIMEOUT` | `2` | Seconds to wait for each reply |
| `ATTEMPTS` | `2` | Tries before the server counts as offline |
| `SHOW_PLUGINS` | `false` | Shows plugin names and versions on the page. Off by default, as they help attackers find known holes. The command line always shows them. |

## The page says "Offline"

The reason is in PHP's error log. The usual causes are:

- `enable-query` is still `false`, or the server hasn't been restarted.
- A firewall blocks UDP on the query port. Opening TCP is not enough.
- `SERVER_PORT` is the game port, but `query.port` is different.

## Good to know

- The page shows player names to anyone who can open it.
- Visitors can't choose which server to query. Otherwise anyone could use your web server to send packets to other hosts.
- Query turns characters outside Latin-1, such as `★` or `─`, into other characters. Vanilla servers do this before sending, so the script can't restore them.

## Requirements

PHP 7.0 or later, with outgoing UDP allowed.

## License

GNU General Public License v3.0. See [LICENSE](LICENSE).
