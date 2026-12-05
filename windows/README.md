# Own — Windows masaüstü uygulaması

Hazırlayan: Mehmet BALKAY

OwnFiles için Windows eşitleme istemcisi. Tasarım: `docs/superpowers/specs/2026-12-05-own-windows-design.md`,
plan: `docs/superpowers/plans/2026-12-05-own-windows-phase1.md`.

## Projeler

| Proje | Hedef | Nerede derlenir |
|---|---|---|
| `src/Own.Core` | `net10.0` — API istemcisi, durum veritabanı, planlayıcı, aktarımlar, güncelleme denetimi | Linux + Windows |
| `tests/Own.Core.Tests` | `net10.0`, xUnit | Linux + Windows |

Windows'a özgü projeler (Cloud Files katmanı, tepsi uygulaması) yalnız Windows CI'da derlenir.

## Geliştirme (Linux)

```bash
# .NET SDK yoksa (LTS):
curl -sSL https://dot.net/v1/dotnet-install.sh | bash -s -- --channel LTS --install-dir /opt/dotnet
/opt/dotnet/dotnet test windows/tests/Own.Core.Tests
```

Sürüm tek kaynaktan gelir: `windows/version.txt` (`x.y.z`).
