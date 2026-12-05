using Own.Core.State;
using Own.Core.Tests.Fakes;

namespace Own.Core.Tests.State;

public class JournalTests
{
    [Fact]
    public void Unfinished_Yalniz_Planned_ve_Running()
    {
        using var d = new TempDir();
        using var s = StateStore.Open(d.File("state.db"));
        var j = new Journal(s);
        var a = j.Plan(OpKind.Upload, null, "a.txt", """{"upload_id":null}""");
        var b = j.Plan(OpKind.Trash, "n2", "b.txt");
        var c = j.Plan(OpKind.Patch, "n3", "c.txt");
        j.Running(a);
        j.Done(b);
        j.Fail(c, "403 forbidden");
        var open = j.Unfinished();
        var op = Assert.Single(open);
        Assert.Equal(a, op.Id);
        Assert.Equal(OpState.Running, op.State);
        Assert.Equal(OpKind.Upload, op.Kind);
        Assert.Single(j.Failed());
        Assert.Equal("403 forbidden", j.Get(c)!.Error);
    }

    [Fact]
    public void Yuk_Guncellenir_ve_Yeniden_Acilista_Okunur()
    {
        using var d = new TempDir();
        long id;
        using (var s = StateStore.Open(d.File("state.db")))
        {
            var j = new Journal(s);
            id = j.Plan(OpKind.Upload, "n1", "a.txt");
            j.Running(id);
            j.Update(id, """{"upload_id":"u-1","received":52428800}""");
        }
        using var s2 = StateStore.Open(d.File("state.db"));
        var op = Assert.Single(new Journal(s2).Unfinished());
        Assert.Equal(id, op.Id);
        Assert.Contains("u-1", op.Payload);
    }

    [Fact]
    public void Islem_Icinde_Geri_Alinan_Plan_Kaybolur()
    {
        using var d = new TempDir();
        using var s = StateStore.Open(d.File("state.db"));
        var j = new Journal(s);
        Assert.ThrowsAny<Exception>(() => s.InTransaction(() =>
        {
            j.Plan(OpKind.Trash, "n1", "a");
            throw new IOException();
        }));
        Assert.Empty(j.Unfinished());
    }
}
