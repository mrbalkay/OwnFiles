using Own.Core.Model;
using Own.Core.State;
using Own.Core.Sync;
using static Own.Core.Tests.Sync.P;

namespace Own.Core.Tests.Sync;

/// <summary>Çökme kurtarma: günlük adımları ve yarım kalmış her işlemden sonra planlayıcının idempotentliği.</summary>
public class RecoveryTests
{
    private static JournalOp Op(long id, OpKind k, string payload = "{}") => new(id, k, "n1", "a.txt", payload, DateTimeOffset.UtcNow, OpState.Running, null);

    [Fact]
    public void Gunluk_Adimlari()
    {
        var steps = Recovery.Plan(
        [
            Op(1, OpKind.Upload, """{"upload_id":"u-1","sha256":"x","size":1,"mtime_ticks":1}"""),
            Op(2, OpKind.Upload, "{}"),
            Op(3, OpKind.Download, """{"temp":"C:\\Own\\.own-tmp\\x"}"""),
            Op(4, OpKind.Trash),
            Op(5, OpKind.Patch, "bozuk json"),
        ]);
        Assert.IsType<RecoveryStep.ResumeUpload>(steps[0]);
        Assert.IsType<RecoveryStep.Forget>(steps[1]);
        Assert.Equal("C:\\Own\\.own-tmp\\x", Assert.IsType<RecoveryStep.DiscardTemp>(steps[2]).TempPath);
        Assert.IsType<RecoveryStep.Forget>(steps[3]);
        Assert.IsType<RecoveryStep.Forget>(steps[4]);
    }

    // Aşağıdakiler: işlem sunucuda/diskte yapılmış ama taban yazılamadan çökülmüş. Yeniden planlama zarar vermemeli.

    [Fact]
    public void Cop_Gonderildi_Taban_Silinmeden_Cokuldu_Sadece_Taban_Silinir() =>
        Assert.Equal([new DeleteBase("n1", "Belgeler\\a.txt")], Plan(Base(), null, RemoteObs.Deleted));

    [Fact]
    public void Patch_Yapildi_Taban_Yazilmadan_Cokuldu_Tekrar_Patch_Yok()
    {
        var n = Node(name: "b.txt", ver: 4);
        Assert.Equal([new UpdateBase("n1", "Belgeler\\b.txt", n)], Plan(Base(), Local("Belgeler\\b.txt"), R(n, "Belgeler\\b.txt")));
    }

    [Fact]
    public void Klasor_Olusturuldu_Taban_Yazilmadan_Cokuldu_Baglanir()
    {
        var n = Node("d1", "Yeni", null, kind: "folder");
        Assert.Equal([new BindExisting(n, "Yeni")], Plan(null, Local("Yeni", dir: true), R(n, "Yeni")));
    }

    [Fact]
    public void Yeni_Dosya_Yuklendi_Taban_Yazilmadan_Cokuldu_Cift_Yukleme_Yok()
    {
        var n = Node("n9", "y.txt", sha: ShaB);
        Assert.Equal([new BindExisting(n, "Belgeler\\y.txt")], Plan(null, Local("Belgeler\\y.txt", sha: ShaB), R(n, "Belgeler\\y.txt")));
    }

    [Fact]
    public void Yeni_Surum_Yuklendi_Taban_Yazilmadan_Cokuldu_Cakisma_Yok()
    {
        var n = Node(ver: 4, sha: ShaB, size: 11);
        Assert.Equal([new UpdateBase("n1", "Belgeler\\a.txt", n)], Plan(Base(), Local(size: 11, mtime: 200, sha: ShaB), R(n, "Belgeler\\a.txt")));
    }

    [Fact]
    public void Yerel_Tasima_Yapildi_Taban_Yazilmadan_Cokuldu()
    {
        // Uzaktan gelen taşıma yerelde uygulandı; taban eski yolda kaldı → yeniden taşıma/PATCH yok.
        var n = Node(parent: "f2", ver: 4);
        Assert.Equal([new UpdateBase("n1", "Arşiv\\a.txt", n)], Plan(Base(), Local("Arşiv\\a.txt"), R(n, "Arşiv\\a.txt")));
    }

    [Fact]
    public void Cakisma_Yeniden_Adlandirildi_Yukleme_Oncesi_Cokuldu_Kopya_Yuklenir()
    {
        var c = "Belgeler\\" + Conflict("a.txt");
        Assert.Equal([new Upload(c, "Belgeler", "f1", null, null, "fail")], Plan(null, Local(c, fid: "x"), null));
    }

    [Fact]
    public void Yerel_Kaldirma_Yapildi_Taban_Silinmeden_Cokuldu() =>
        Assert.Equal([new DeleteBase("n1", "Belgeler\\a.txt")], Plan(Base(), null, RemoteObs.Deleted));
}
