using System.Text.Json;
using Own.Core.State;

namespace Own.Core.Sync;

/// <summary>Açılışta bitmemiş bir günlük kaydı için yapılacak.</summary>
public abstract record RecoveryStep(long OpId, string RelPath)
{
    /// <summary>Yarım yükleme: aynı günlük kaydıyla yeniden çalıştırılınca <c>GET uploads/{id}</c> ile kaldığı yerden sürer.</summary>
    public sealed record ResumeUpload(long OpId, string RelPath, string? NodeId) : RecoveryStep(OpId, RelPath);

    /// <summary>Yarım indirme: geçici dosya silinir, öğe yeniden planlanır.</summary>
    public sealed record DiscardTemp(long OpId, string RelPath, string TempPath) : RecoveryStep(OpId, RelPath);

    /// <summary>Diğer işlemler: gerçek durum (disk + sunucu) uzlaştırmayla yeniden okunur; kayıt kapatılır.</summary>
    public sealed record Forget(long OpId, string RelPath) : RecoveryStep(OpId, RelPath);
}

/// <summary>
/// Çökme sonrası kurtarma (§5.8). Ağ/disk işlemlerinin hepsi uzlaştırmada idempotenttir (planlayıcı yarım kalmış bir işlemin
/// sonucunu "zaten yapılmış" ya da "henüz yapılmamış" olarak doğru sınıflar); yalnız yükleme (sunucudaki yarım veri) ve indirme
/// (geçici dosya) için ek adım gerekir.
/// </summary>
public static class Recovery
{
    public static IReadOnlyList<RecoveryStep> Plan(IEnumerable<JournalOp> unfinished)
    {
        var steps = new List<RecoveryStep>();
        foreach (var op in unfinished)
        {
            switch (op.Kind)
            {
                case OpKind.Upload when Field(op.Payload, "upload_id") is { Length: > 0 }:
                    steps.Add(new RecoveryStep.ResumeUpload(op.Id, op.RelPath, op.NodeId));
                    break;
                case OpKind.Download when Field(op.Payload, "temp") is { Length: > 0 } temp:
                    steps.Add(new RecoveryStep.DiscardTemp(op.Id, op.RelPath, temp));
                    break;
                default:
                    steps.Add(new RecoveryStep.Forget(op.Id, op.RelPath));
                    break;
            }
        }
        return steps;
    }

    private static string? Field(string json, string name)
    {
        try
        {
            using var doc = JsonDocument.Parse(json);
            return doc.RootElement.ValueKind == JsonValueKind.Object && doc.RootElement.TryGetProperty(name, out var v) && v.ValueKind == JsonValueKind.String
                ? v.GetString()
                : null;
        }
        catch (JsonException)
        {
            return null;
        }
    }
}
