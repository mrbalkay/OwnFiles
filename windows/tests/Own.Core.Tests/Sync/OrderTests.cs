using Own.Core.Sync;
using static Own.Core.Tests.Sync.P;

namespace Own.Core.Tests.Sync;

public class OrderTests
{
    [Fact]
    public void A_FolderCreationBeforeChildren_ShallowFirst()
    {
        var o = Planner.Order(
        [
            new Upload("Yeni\\Alt\\b.txt", "Yeni\\Alt", null, null, null),
            new CreateRemoteFolder("Yeni\\Alt", "Yeni", null),
            new CreateRemoteFolder("Yeni", "", null),
        ]);
        Assert.Equal(["Yeni", "Yeni\\Alt", "Yeni\\Alt\\b.txt"], o.Select(x => x.RelPath));
    }

    [Fact]
    public void B_DeletesLast_DeepestFirst()
    {
        var o = Planner.Order(
        [
            new TrashRemote("a", "X\\a.txt", false),
            new RemoveLocal("d", "Y", true),
            new RemoveLocal("e", "Z\\Q\\e.txt", false),
            new Upload("b.txt", "", null, null, null),
        ]);
        Assert.IsType<Upload>(o[0]);
        Assert.Equal(["Z\\Q\\e.txt", "X\\a.txt", "Y"], o.Skip(1).Select(x => x.RelPath));
    }

    [Fact]
    public void C_MovesBeforeDeletes()
    {
        var o = Planner.Order(
        [
            new RemoveLocal("f", "Eski", true),
            new MoveLocal("n", "Eski\\a.txt", "Yeni\\a.txt"),
        ]);
        Assert.IsType<MoveLocal>(o[0]);
        Assert.IsType<RemoveLocal>(o[1]);
    }

    [Fact]
    public void D_DuplicatesRemoved()
    {
        var o = Planner.Order([new TrashRemote("a", "a.txt", false), new TrashRemote("a", "a.txt", false)]);
        Assert.Single(o);
    }

    [Fact]
    public void NestedDeletesCollapsedIntoFolder()
    {
        var o = Planner.Order(
        [
            new TrashRemote("c", "Klasör\\Alt\\c.txt", false),
            new TrashRemote("f", "klasör", true),
            new TrashRemote("x", "Klasör2\\x.txt", false),
            new RemoveLocal("r", "R\\a.txt", false),
            new RemoveLocal("rd", "R", true),
        ]);
        Assert.Equal(["Klasör2\\x.txt", "klasör", "R"], o.Select(x => x.RelPath));
    }

    [Fact]
    public void ItemSequenceKeepsItsOrder_Conflict()
    {
        var n = Node(ver: 4, sha: ShaB);
        var plan = Plan(Base(), Local(size: 11, mtime: 200, sha: ShaC), R(n, "Belgeler\\a.txt"));
        Assert.Equal(plan.Where(a => a is not Notify), Planner.Order(plan).Where(a => a is not Notify));
    }

    [Fact]
    public void ItemSequenceKeepsItsOrder_PatchThenUpload()
    {
        var plan = Plan(Base(), Local("Arşiv\\a.txt", size: 11, mtime: 200), null);
        Assert.Equal(plan, Planner.Order(plan));
    }

    [Fact]
    public void ConflictRenameBeforeMoveIntoSamePath()
    {
        var plan = Plan(Base(), Local(), R(Node(name: "b.txt", ver: 4), "Belgeler\\b.txt"), Ctx(localOnly: ["Belgeler\\b.txt"]));
        var o = Planner.Order(plan);
        Assert.IsType<RenameLocalForConflict>(o[0]);
        Assert.IsType<MoveLocal>(o[1]);
    }
}

public class MassDeleteTests
{
    private static List<SyncAction> Trashes(int n) => Enumerable.Range(0, n).Select(i => (SyncAction)new TrashRemote("n" + i, $"d{i}.txt", false)).ToList();

    [Fact]
    public void MoreThan30Percent_HeldAndAsked()
    {
        var actions = Trashes(40);
        actions.Add(new Upload("x.txt", "", null, null, null));
        var g = Planner.GuardMassDelete(actions, totalItems: 100);
        Assert.DoesNotContain(g, a => a is TrashRemote);
        var ask = Assert.Single(g.OfType<AskMassDelete>());
        Assert.Equal(40, ask.Count);
        Assert.True(ask.Remote);
        Assert.Equal(40, ask.Held.Count);
        Assert.Contains(g, a => a is Upload);
    }

    [Fact]
    public void UnderThreshold_Passes()
    {
        var g = Planner.GuardMassDelete(Trashes(25), totalItems: 100);
        Assert.Equal(25, g.Count(a => a is TrashRemote));
        Assert.Empty(g.OfType<AskMassDelete>());
    }

    [Fact]
    public void FewDeletesInSmallTree_NotAsked() =>
        Assert.Empty(Planner.GuardMassDelete(Trashes(3), totalItems: 4).OfType<AskMassDelete>());

    [Fact]
    public void Over500_AlwaysAsked() =>
        Assert.Single(Planner.GuardMassDelete(Trashes(501), totalItems: 100_000).OfType<AskMassDelete>());

    [Fact]
    public void RemoteMassDelete_AsksForLocalRemoval()
    {
        var rm = Enumerable.Range(0, 50).Select(i => (SyncAction)new RemoveLocal("n" + i, $"d{i}", false)).ToList();
        var ask = Assert.Single(Planner.GuardMassDelete(rm, 100).OfType<AskMassDelete>());
        Assert.False(ask.Remote);
    }
}
