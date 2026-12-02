<p align="center"><img src="logo/odmp-logo.svg" alt="ODMP" width="360"></p>

# Open Dart Match Protocol (ODMP)

Protocol for transferring X01 dart matches from a scoring system to a receiver, live and after the match.
The specification is [`PROTOCOL.md`](PROTOCOL.md) (version 1.0).

| Path | Content |
|---|---|
| `PROTOCOL.md` | The specification |
| `schema/odmp-1.schema.json` | JSON Schema of the message format (section 15) |
| `examples/valid/` | Valid messages for every format (test vectors, section 15) |
| `examples/invalid/` | Invalid messages; `_expect.code` names the expected `reject` code |
| `examples/accepted/` | Rule violations a receiver accepts, because rules are the sender's responsibility |
| `src/`, `tests/`, `tools/` | PHP 8 reference implementation of the sender rules and the receiver, with its tests |
| `logo/` | Logo (`odmp-logo.svg`) and mark (`odmp-mark.svg`) |

```bash
php tools/build.php     # regenerate the examples
php tests/run.php       # run all tests
```

## License

MIT, see [`LICENSE`](LICENSE).
