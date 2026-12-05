using Own.Core.Model;
using Own.Core.Sync;
using static Own.Core.Tests.Sync.P;

namespace Own.Core.Tests.Sync;

/// <summary>Karar tablosu (§5.5): her satır için en az bir test; adlar satır numarasıyla başlar.</summary>
public class PlannerTests
{
    private const string A = "Belgeler\\a.txt";

    // ------------------------------------------------------------------ 1–4

    [Fact]
    public void Row01_Unchanged_Noop() => Assert.Empty(Plan(Base(), Local(), R(Node(), A)));

    [Fact]
    public void Row01_RemoteUnknown_Noop() => Assert.Empty(Plan(Base(), Local(), null));

    [Fact]
    public void Row02_LocalModified_UploadVersionWithIfVersion()
    {
        var a = Plan(Base(), Local(size: 12, mtime: 200), null);
        Assert.Equal([new Upload(A, "Belgeler", "f1", "n1", 3, "fail")], a);
    }

    [Fact]
    public void Row02_MtimeChangedButSameContent_OnlyUpdateBase()
    {
        var a = Plan(Base(), Local(mtime: 200, sha: ShaA), null);
        Assert.Equal([new UpdateBase("n1", A, null)], a);
    }

    [Fact]
    public void Row03_RemoteModified_Dehydrated_UpdatePlaceholder()
    {
        var n = Node(ver: 4, sha: ShaB, size: 20);
        Assert.Equal([new UpdatePlaceholder(n, A)], Plan(Base(), Local(hydrated: false), R(n, A)));
    }

    [Fact]
    public void Row03_RemoteModified_Hydrated_Download()
    {
        var n = Node(ver: 4, sha: ShaB, size: 20);
        Assert.Equal([new Download(n, A)], Plan(Base(), Local(), R(n, A)));
    }

    [Fact]
    public void Row03_RemoteModified_PinnedPlaceholder_Download()
    {
        var n = Node(ver: 4, sha: ShaB);
        var a = Plan(Base(), Local(hydrated: false, pinned: true), R(n, A));
        Assert.Contains(new Download(n, A), a);
    }

    [Fact]
    public void Row03_RemoteModifiedWithoutSha_UsesVersionAndSize()
    {
        var n = Node(ver: 4, sha: null, size: 10);
        Assert.Equal([new Download(n, A)], Plan(Base(sha: null), Local(), R(n, A)));
    }

    [Fact]
    public void Row04_BothModified_DifferentContent_ConflictCopyLocal()
    {
        var n = Node(ver: 4, sha: ShaB);
        var c = "Belgeler\\" + Conflict("a.txt");
        var a = Plan(Base(), Local(size: 11, mtime: 200, sha: ShaC), R(n, A));
        Assert.Equal(
        [
            new RenameLocalForConflict("n1", A, c),
            new Upload(c, "Belgeler", "f1", null, null, "fail"),
            new Download(n, A),
            new Notify(NotifyKind.Conflict, A, "Çakışma: a.txt — iki sürüm de saklandı"),
        ], a);
    }

    [Fact]
    public void Row04_BothModified_SameContent_OnlyUpdateBase()
    {
        var n = Node(ver: 4, sha: ShaB);
        Assert.Equal([new UpdateBase("n1", A, n)], Plan(Base(), Local(size: 11, mtime: 200, sha: ShaB), R(n, A)));
    }

    [Fact]
    public void Row04_ConflictName_SkipsTakenNames()
    {
        var n = Node(ver: 4, sha: ShaB);
        var taken = new HashSet<string> { "Belgeler\\" + Conflict("a.txt") };
        var a = Plan(Base(), Local(size: 11, mtime: 200), R(n, A), Ctx(taken));
        Assert.Equal(new RenameLocalForConflict("n1", A, "Belgeler\\" + ConflictName("a.txt", "2")), a[0]);
    }

    [Fact]
    public void Row04_UnknownLocalSha_IsConflictNotOverwrite()
    {
        var n = Node(ver: 4, sha: ShaB);
        var a = Plan(Base(), Local(size: 11, mtime: 200, sha: null), R(n, A));
        Assert.IsType<RenameLocalForConflict>(a[0]);
        Assert.DoesNotContain(a, x => x is Upload { TargetNodeId: not null });
    }

    // ------------------------------------------------------------------ 5–6

    [Fact]
    public void Row05_LocalNewFile_UploadFail()
    {
        Assert.Equal([new Upload("Belgeler\\yeni.txt", "Belgeler", "f1", null, null, "fail")],
            Plan(null, Local("Belgeler\\yeni.txt", fid: "x"), null));
    }

    [Fact]
    public void Row05_LocalNewFolder_CreateRemoteFolder() =>
        Assert.Equal([new CreateRemoteFolder("Yeni", "", null)], Plan(null, Local("Yeni", dir: true), null));

    [Fact]
    public void Row05_LocalNewInsidePendingFolder_ParentResolvedLater() =>
        Assert.Equal([new Upload("Yeni\\b.txt", "Yeni", null, null, null, "fail")], Plan(null, Local("Yeni\\b.txt"), null));

    [Fact]
    public void Row05_Ignored_Noop()
    {
        Assert.Empty(Plan(null, Local("Belgeler\\~$rapor.docx"), null));
        Assert.Empty(Plan(null, Local("Belgeler\\Thumbs.db"), null));
        Assert.Empty(Plan(null, Local(".own-tmp\\x", dir: false), null));
    }

    [Fact]
    public void Row05_InvalidName_Error()
    {
        var a = Plan(null, Local("Belgeler\\ad."), null);
        Assert.Equal([new MarkError(null, "Belgeler\\ad.", "Geçersiz ad: sonda nokta olamaz")], a);
    }

    [Fact]
    public void Row05_IntoVirtualSharedFolder_Error() =>
        Assert.Equal([new MarkError(null, Shared + "\\x.txt", Planner.MsgVirtualShared)], Plan(null, Local(Shared + "\\x.txt"), null));

    [Fact]
    public void Row05_IntoViewerTree_ReadonlyBlocked() =>
        Assert.Equal([new MarkReadonlyBlocked(null, Shared + "\\Okuma\\x.txt", Planner.MsgReadOnly)], Plan(null, Local(Shared + "\\Okuma\\x.txt"), null));

    [Fact]
    public void Row05_IntoEditorTree_Upload() =>
        Assert.Equal([new Upload(Shared + "\\Proje\\x.txt", Shared + "\\Proje", "s1", null, null, "fail")], Plan(null, Local(Shared + "\\Proje\\x.txt"), null));

    [Fact]
    public void Row05_ParentMissing_Waits() => Assert.Empty(Plan(null, Local("Bilinmeyen\\x.txt"), null));

    [Fact]
    public void Row06_BothNew_SameContent_Bind()
    {
        var n = Node("n7", "b.txt", sha: ShaB);
        Assert.Equal([new BindExisting(n, "Belgeler\\b.txt")], Plan(null, Local("Belgeler\\b.txt", sha: ShaB), R(n, "Belgeler\\b.txt")));
    }

    [Fact]
    public void Row06_BothNew_DifferentContent_Conflict()
    {
        var n = Node("n7", "b.txt", sha: ShaB);
        var c = "Belgeler\\" + Conflict("b.txt");
        var a = Plan(null, Local("Belgeler\\b.txt", sha: ShaC), R(n, "Belgeler\\b.txt"));
        Assert.Equal(
        [
            new RenameLocalForConflict(null, "Belgeler\\b.txt", c),
            new Upload(c, "Belgeler", "f1", null, null, "fail"),
            new CreatePlaceholder("n7", "Belgeler\\b.txt", n),
            new Notify(NotifyKind.Conflict, "Belgeler\\b.txt", "Çakışma: b.txt — iki sürüm de saklandı"),
        ], a);
    }

    [Fact]
    public void Row06_BothNewFolders_Merge()
    {
        var n = Node("d7", "Fotoğraflar", parent: null, kind: "folder");
        Assert.Equal([new BindExisting(n, "Fotoğraflar")], Plan(null, Local("Fotoğraflar", dir: true), R(n, "Fotoğraflar")));
    }

    [Fact]
    public void Row06_KindMismatch_LocalFolderRenamed()
    {
        var n = Node("n7", "X", parent: null);
        var a = Plan(null, Local("X", dir: true), R(n, "X"));
        Assert.Equal(new RenameLocalForConflict(null, "X", Conflict("X")), a[0]);
        Assert.Equal(new CreateRemoteFolder(Conflict("X"), "", null), a[1]);
        Assert.Equal(new CreatePlaceholder("n7", "X", n), a[2]);
    }

    // ------------------------------------------------------------------ 7–11

    [Fact]
    public void Row07_LocalDeleted_TrashRemote() =>
        Assert.Equal([new TrashRemote("n1", A, false)], Plan(Base(), null, null));

    [Fact]
    public void Row07_LocalDeletedFolder_UnknownRemoteChild_NotTrashed_Recreated()
    {
        var b = Dir("Belgeler", "f1");
        var a = Plan(b, null, null, Ctx(subtreeChanged: id => id == "f1"));
        Assert.DoesNotContain(a, x => x is TrashRemote);
        Assert.Equal([new CreatePlaceholder("f1", "Belgeler", null)], a);
    }

    [Fact]
    public void Row07_LocalDeletedFolder_AllKnown_Trash() =>
        Assert.Equal([new TrashRemote("f1", "Belgeler", true)], Plan(Dir("Belgeler", "f1"), null, null));

    [Fact]
    public void Row08_LocalDeleted_RemoteModified_RecreatePlaceholder()
    {
        var n = Node(ver: 4, sha: ShaB);
        var a = Plan(Base(), null, R(n, A));
        Assert.Equal([new CreatePlaceholder("n1", A, n)], a);
    }

    [Fact]
    public void Row08_LocalDeleted_RemoteMoved_RecreateAtNewPlace()
    {
        var n = Node(parent: "f2", ver: 4);
        Assert.Equal([new CreatePlaceholder("n1", "Arşiv\\a.txt", n)], Plan(Base(), null, R(n, "Arşiv\\a.txt")));
    }

    [Fact]
    public void Row08_LocalDeletedChild_AncestorMovedRemotely_NotTrashed()
    {
        var n = Node(); // kendisi değişmedi ama üst klasör taşındı → yol değişti
        var a = Plan(Base(), null, R(n, "Arşiv\\Belgeler\\a.txt"));
        Assert.Equal([new CreatePlaceholder("n1", "Arşiv\\Belgeler\\a.txt", n)], a);
    }

    [Fact]
    public void Row09_RemoteDeleted_LocalUnchanged_RemoveLocal()
    {
        Assert.Equal([new RemoveLocal("n1", A, false)], Plan(Base(), Local(), RemoteObs.Deleted));
        Assert.Equal([new RemoveLocal("n1", A, false)], Plan(Base(), Local(hydrated: false), R(Node() with { TrashedAt = DateTimeOffset.UtcNow }, A)));
    }

    [Fact]
    public void Row09_AccessLost_RemoveLocal() =>
        Assert.Equal([new RemoveLocal("n1", A, false)], Plan(Base(), Local(), new RemoteObs(null, null)));

    [Fact]
    public void Row09_FolderAllSynced_RemoveLocal() =>
        Assert.Equal([new RemoveLocal("f1", "Belgeler", true)], Plan(Dir("Belgeler", "f1"), Local("Belgeler", dir: true), RemoteObs.Deleted));

    [Fact]
    public void Row09_FolderWithUnsyncedChild_KeptAsLocalNew()
    {
        var a = Plan(Dir("Belgeler", "f1"), Local("Belgeler", dir: true), RemoteObs.Deleted, Ctx(unsynced: p => p == "Belgeler"));
        Assert.Equal([new DeleteBase("f1", "Belgeler")], a);
    }

    [Fact]
    public void Row10_RemoteDeleted_LocalModified_ReuploadedInPlace()
    {
        var a = Plan(Base(), Local(size: 11, mtime: 200), RemoteObs.Deleted);
        Assert.Equal(
        [
            new DeleteBase("n1", A),
            new Upload(A, "Belgeler", "f1", null, null, "fail"),
            new Notify(NotifyKind.Recovered, A, "a.txt sunucuda silinmişti, yerel değişiklik yeniden yüklendi"),
        ], a);
    }

    [Fact]
    public void Row10_UnsharedTree_LocalModified_MovedToRootAndUploaded()
    {
        var p = Shared + "\\Okuma\\a.txt";
        var a = Plan(Base(p, parent: "s2", access: "editor", owner: 3), Local(p, size: 11, mtime: 200), new RemoteObs(null, null));
        Assert.Equal(
        [
            new DeleteBase("n1", p),
            new MoveLocal(null, p, "a.txt"),
            new Upload("a.txt", "", null, null, null, "fail"),
            new Notify(NotifyKind.Recovered, "a.txt", "a.txt sunucuda silinmişti, yerel değişiklik yeniden yüklendi"),
        ], a);
    }

    [Fact]
    public void Row10_RootNameTaken_UsesConflictName()
    {
        var p = Shared + "\\Okuma\\a.txt";
        var a = Plan(Base(p, parent: "s2"), Local(p, size: 11, mtime: 200), RemoteObs.Deleted, Ctx(taken: ["a.txt"]));
        Assert.Equal(new MoveLocal(null, p, Conflict("a.txt")), a[1]);
    }

    [Fact]
    public void Row10_PendingLocalState_TreatedAsModified()
    {
        var a = Plan(Base(state: SyncState.LocalModified), Local(), RemoteObs.Deleted);
        Assert.Contains(new Upload(A, "Belgeler", "f1", null, null, "fail"), a);
    }

    [Fact]
    public void Row11_BothDeleted_DeleteBase() =>
        Assert.Equal([new DeleteBase("n1", A)], Plan(Base(), null, RemoteObs.Deleted));

    // ------------------------------------------------------------------ 12–20

    [Fact]
    public void Row12_LocalRename_Patch() =>
        Assert.Equal([new PatchRemote("n1", A, "Belgeler\\b.txt", "b.txt", false, "f1", "Belgeler", 3)],
            Plan(Base(), Local("Belgeler\\b.txt"), null));

    [Fact]
    public void Row12_LocalMove_PatchParent() =>
        Assert.Equal([new PatchRemote("n1", A, "Arşiv\\a.txt", null, true, "f2", "Arşiv", 3)], Plan(Base(), Local("Arşiv\\a.txt"), null));

    [Fact]
    public void Row12_LocalMoveToRoot_PatchNullParent() =>
        Assert.Equal([new PatchRemote("n1", A, "a.txt", null, true, null, "", 3)], Plan(Base(), Local("a.txt"), null));

    [Fact]
    public void Row12_LocalMoveIntoNewFolder_ParentResolvedLater() =>
        Assert.Equal([new PatchRemote("n1", A, "Yeni\\a.txt", null, true, null, "Yeni", 3)], Plan(Base(), Local("Yeni\\a.txt"), null));

    [Fact]
    public void Row12_ChildOfLocallyMovedFolder_OnlyBaseUpdated()
    {
        // Klasör "Belgeler" → "Arşiv\Belgeler" taşındı; çocuğun üstü hâlâ aynı düğüm (f1).
        var ctx = Ctx() with
        {
            Parent = p => p == "Arşiv\\Belgeler\\a.txt" ? new ParentInfo(ParentKind.Folder, "Arşiv\\Belgeler", "f1", "owner", 1) : Folders[RelPath.Parent(p)],
        };
        Assert.Equal([new UpdateBase("n1", "Arşiv\\Belgeler\\a.txt", null)], Plan(Base(), Local("Arşiv\\Belgeler\\a.txt"), null, ctx));
    }

    [Fact]
    public void Row12_MoveIntoViewerTree_MovedBack()
    {
        var p = Shared + "\\Okuma\\a.txt";
        Assert.Equal([new MoveLocal("n1", p, A), new Notify(NotifyKind.ReadOnly, A, Planner.MsgReadOnly)], Plan(Base(), Local(p), null));
    }

    [Fact]
    public void Row12_MoveIntoVirtualShared_MovedBack()
    {
        var p = Shared + "\\a.txt";
        Assert.Equal([new MoveLocal("n1", p, A), new Notify(NotifyKind.Error, A, Planner.MsgVirtualShared)], Plan(Base(), Local(p), null));
    }

    [Fact]
    public void Row12_CrossOwnerMove_MovedBack()
    {
        var p = Shared + "\\Proje\\a.txt";
        Assert.Equal([new MoveLocal("n1", p, A), new Notify(NotifyKind.Error, A, Planner.MsgCrossOwner)], Plan(Base(), Local(p), null));
    }

    [Fact]
    public void Row12_MoveWithinSharedTree_Patch()
    {
        var from = Shared + "\\Proje\\a.txt";
        var to = Shared + "\\Proje\\Alt\\a.txt";
        Assert.Equal([new PatchRemote("n1", from, to, null, true, "s1a", Shared + "\\Proje\\Alt", 3)],
            Plan(Base(from, parent: "s1", access: "editor", owner: 2), Local(to), null));
    }

    [Fact]
    public void Row12_SharedRootMovedLocally_MovedBack()
    {
        var p = Shared + "\\Proje";
        var a = Plan(Dir(p, "s1", "x", "editor", 2), Local("Proje", dir: true, fid: "fid-s1"), null);
        Assert.Equal([new MoveLocal("s1", "Proje", p), new Notify(NotifyKind.Error, p, Planner.MsgSharedRoot)], a);
    }

    [Fact]
    public void Row12_RenameToInvalidName_Error() =>
        Assert.Equal([new MarkError("n1", "Belgeler\\b.", "Geçersiz ad: sonda nokta olamaz")], Plan(Base(), Local("Belgeler\\b."), null));

    [Fact]
    public void Row13_RemoteMove_MoveLocal()
    {
        var n = Node(parent: "f2", ver: 4);
        Assert.Equal([new MoveLocal("n1", A, "Arşiv\\a.txt"), new UpdateBase("n1", "Arşiv\\a.txt", n)], Plan(Base(), Local(), R(n, "Arşiv\\a.txt")));
    }

    [Fact]
    public void Row13_RemoteMove_TargetOccupiedByLocalOnly_ConflictRenameFirst()
    {
        var n = Node(name: "b.txt", ver: 4);
        var target = "Belgeler\\b.txt";
        var a = Plan(Base(), Local(), R(n, target), Ctx(localOnly: [target]));
        Assert.Equal(new RenameLocalForConflict(null, target, "Belgeler\\" + Conflict("b.txt")), a[0]);
        Assert.Equal(new MoveLocal("n1", A, target), a[1]);
    }

    [Fact]
    public void Row13_ChildOfRemotelyMovedFolder_OnlyBaseUpdated()
    {
        var n = Node(); // kendi üstü/adı aynı; üst klasör taşındı
        Assert.Equal([new UpdateBase("n1", "Arşiv\\Belgeler\\a.txt", n)], Plan(Base(), Local(), R(n, "Arşiv\\Belgeler\\a.txt")));
    }

    [Fact]
    public void Row14_BothMovedDifferently_RemoteWins()
    {
        var n = Node(name: "uzak.txt", ver: 4);
        var a = Plan(Base(), Local("Arşiv\\yerel.txt"), R(n, "Belgeler\\uzak.txt"));
        Assert.Equal([new MoveLocal("n1", "Arşiv\\yerel.txt", "Belgeler\\uzak.txt"), new UpdateBase("n1", "Belgeler\\uzak.txt", n)], a);
    }

    [Fact]
    public void Row14_BothMovedSame_OnlyBase()
    {
        var n = Node(name: "b.txt", ver: 4);
        Assert.Equal([new UpdateBase("n1", "Belgeler\\b.txt", n)], Plan(Base(), Local("Belgeler\\b.txt"), R(n, "Belgeler\\b.txt")));
    }

    [Fact]
    public void Row14_BothMoved_LocalContentChanged_MoveThenUpload()
    {
        var n = Node(name: "uzak.txt", ver: 4);
        var a = Plan(Base(), Local("Arşiv\\yerel.txt", size: 11, mtime: 200), R(n, "Belgeler\\uzak.txt"));
        Assert.Equal([new MoveLocal("n1", "Arşiv\\yerel.txt", "Belgeler\\uzak.txt"), new Upload("Belgeler\\uzak.txt", "Belgeler", "f1", "n1", 4, "fail")], a);
    }

    [Fact]
    public void Row15_LocalModifiedAndMoved_PatchThenUpload()
    {
        var a = Plan(Base(), Local("Arşiv\\a.txt", size: 11, mtime: 200), null);
        Assert.Equal([new PatchRemote("n1", A, "Arşiv\\a.txt", null, true, "f2", "Arşiv", 3), new Upload("Arşiv\\a.txt", "Arşiv", "f2", "n1", 3, "fail")], a);
    }

    [Fact]
    public void Row16_LocalModified_RemoteMoved_MoveThenUploadWithRemoteVersion()
    {
        var n = Node(parent: "f2", ver: 5);
        var a = Plan(Base(), Local(size: 11, mtime: 200), R(n, "Arşiv\\a.txt"));
        Assert.Equal([new MoveLocal("n1", A, "Arşiv\\a.txt"), new Upload("Arşiv\\a.txt", "Arşiv", "f2", "n1", 5, "fail")], a);
    }

    [Fact]
    public void Row17_ViewerTree_LocalEdit_ReadonlyBlocked()
    {
        var p = Shared + "\\Okuma\\a.txt";
        var a = Plan(Base(p, parent: "s2", access: "viewer", owner: 3), Local(p, size: 11, mtime: 200), null);
        Assert.Equal([new MarkReadonlyBlocked("n1", p, Planner.MsgReadOnly), new Notify(NotifyKind.ReadOnly, p, Planner.MsgReadOnly)], a);
        Assert.DoesNotContain(a, x => x is Upload);
    }

    [Fact]
    public void Row17_ViewerTree_LocalDelete_Restored()
    {
        var p = Shared + "\\Okuma\\a.txt";
        var a = Plan(Base(p, parent: "s2", access: "viewer", owner: 3), null, null);
        Assert.Equal([new CreatePlaceholder("n1", p, null), new Notify(NotifyKind.ReadOnly, p, Planner.MsgReadOnly)], a);
    }

    [Fact]
    public void Row17_ViewerTree_LocalMove_MovedBack()
    {
        var p = Shared + "\\Okuma\\a.txt";
        var a = Plan(Base(p, parent: "s2", access: "commenter", owner: 3), Local(Shared + "\\Okuma\\b.txt"), null);
        Assert.Equal(new MoveLocal("n1", Shared + "\\Okuma\\b.txt", p), a[0]);
        Assert.DoesNotContain(a, x => x is PatchRemote);
    }

    [Fact]
    public void Row17_ViewerTree_LocalEdit_RemoteChanged_LocalKeptAsLocalOnlyCopy()
    {
        var p = Shared + "\\Okuma\\a.txt";
        var n = Node(parent: "s2", ver: 4, sha: ShaB, access: "viewer", owner: 3);
        var c = Shared + "\\Okuma\\" + Conflict("a.txt");
        var a = Plan(Base(p, parent: "s2", access: "viewer", owner: 3), Local(p, size: 11, mtime: 200), R(n, p));
        Assert.Equal(
        [
            new RenameLocalForConflict("n1", p, c),
            new CreatePlaceholder("n1", p, n),
            new MarkReadonlyBlocked(null, c, Planner.MsgReadOnly),
            new Notify(NotifyKind.ReadOnly, p, Planner.MsgReadOnly),
        ], a);
    }

    [Fact]
    public void Row17_SharedRootDeletedLocally_Restored()
    {
        var p = Shared + "\\Proje";
        var a = Plan(Dir(p, "s1", "x", "editor", 2), null, null);
        Assert.Equal([new CreatePlaceholder("s1", p, null), new Notify(NotifyKind.Error, p, Planner.MsgSharedRoot)], a);
    }

    [Fact]
    public void Row18_RoleDropped_SetReadOnlyAndBlockPendingEdits()
    {
        var p = Shared + "\\Proje\\a.txt";
        var n = Node(parent: "s1", access: "viewer", owner: 2);
        Assert.Equal([new SetReadOnlyAttr(p, true), new UpdateBase("n1", p, n)], Plan(Base(p, parent: "s1", access: "editor", owner: 2), Local(p), R(n, p)));
        var a = Plan(Base(p, parent: "s1", access: "editor", owner: 2), Local(p, size: 11, mtime: 200), R(n, p));
        Assert.Equal(new SetReadOnlyAttr(p, true), a[0]);
        Assert.Contains(new MarkReadonlyBlocked("n1", p, Planner.MsgReadOnly), a);
        Assert.DoesNotContain(a, x => x is Upload);
    }

    [Fact]
    public void Row18_RoleRaised_ClearReadOnly()
    {
        var p = Shared + "\\Okuma\\a.txt";
        var n = Node(parent: "s2", access: "editor", owner: 3);
        Assert.Equal(new SetReadOnlyAttr(p, false), Plan(Base(p, parent: "s2", access: "viewer", owner: 3), Local(p), R(n, p))[0]);
    }

    [Fact]
    public void Row19_CaseOnlyRename_Patch() =>
        Assert.Equal([new PatchRemote("n1", A, "Belgeler\\A.TXT", "A.TXT", false, "f1", "Belgeler", 3)], Plan(Base(), Local("Belgeler\\A.TXT"), null));

    [Fact]
    public void Row19_RemoteCaseOnlyRename_MoveLocalNoConflict()
    {
        var n = Node(name: "A.txt", ver: 4);
        var a = Plan(Base(), Local(), R(n, "Belgeler\\A.txt"), Ctx(localOnly: ["Belgeler\\A.txt"]));
        Assert.Equal([new MoveLocal("n1", A, "Belgeler\\A.txt"), new UpdateBase("n1", "Belgeler\\A.txt", n)], a);
    }

    [Fact]
    public void Row20_RemoteNew_CreatePlaceholder()
    {
        var n = Node("n9", "yeni.pdf");
        Assert.Equal([new CreatePlaceholder("n9", "Belgeler\\yeni.pdf", n)], Plan(null, null, R(n, "Belgeler\\yeni.pdf")));
    }

    [Fact]
    public void Row20_RemoteNewWithUnsafeName_Error()
    {
        var n = Node("n9", "a:b");
        Assert.IsType<MarkError>(Assert.Single(Plan(null, null, R(n, "Belgeler\\a:b"))));
    }

    [Fact]
    public void Row20_RemoteTrashedUnknown_Noop() =>
        Assert.Empty(Plan(null, null, R(Node("n9") with { TrashedAt = DateTimeOffset.UtcNow }, "Belgeler\\a.txt")));

    // ------------------------------------------------------------------ çevrimdışı kuyruk, geri çekilme, pin

    [Fact]
    public void Offline_LocalEdit_Queued_ThenUploadedWhenOnline()
    {
        Assert.Equal([new MarkPending("n1", A, SyncState.LocalModified)], Plan(Base(), Local(size: 11, mtime: 200), null, Ctx(online: false)));
        var b = Base(state: SyncState.LocalModified);
        Assert.Equal([new Upload(A, "Belgeler", "f1", "n1", 3, "fail")], Plan(b, Local(size: 11, mtime: 200), null));
    }

    [Theory]
    [InlineData("new", SyncState.LocalNew)]
    [InlineData("delete", SyncState.Trashing)]
    [InlineData("move", SyncState.Moving)]
    public void Offline_Kinds(string what, SyncState expected)
    {
        var a = what switch
        {
            "new" => Plan(null, Local("Belgeler\\y.txt"), null, Ctx(online: false)),
            "delete" => Plan(Base(), null, null, Ctx(online: false)),
            _ => Plan(Base(), Local("Belgeler\\b.txt"), null, Ctx(online: false)),
        };
        Assert.Equal(expected, Assert.IsType<MarkPending>(Assert.Single(a)).State);
    }

    [Fact]
    public void Offline_LocalOnlyActions_StillRun() =>
        Assert.Equal([new UpdateBase("n1", A, null)], Plan(Base(), Local(mtime: 200, sha: ShaA), null, Ctx(online: false)));

    [Fact]
    public void Backoff_ErrorBeforeRetryAt_Skipped()
    {
        var b = Base(state: SyncState.Error) with { RetryAt = DateTimeOffset.Parse("2026-12-05T12:00:00Z") };
        Assert.Empty(Plan(b, Local(size: 11, mtime: 200), null));
        var due = b with { RetryAt = DateTimeOffset.Parse("2026-12-05T11:00:00Z") };
        Assert.Contains(new Upload(A, "Belgeler", "f1", "n1", 3, "fail"), Plan(due, Local(size: 11, mtime: 200), null));
    }

    [Fact]
    public void Error_ResolvedWithoutChange_ClearsState() =>
        Assert.Equal([new UpdateBase("n1", A, null)], Plan(Base(state: SyncState.Error), Local(), null));

    [Fact]
    public void Pinned_Dehydrated_Hydrate() =>
        Assert.Equal([new HydrateLocal("n1", A)], Plan(Base(), Local(hydrated: false, pinned: true), null));

    [Fact]
    public void Dehydrated_Placeholder_NotSeenAsLocalChange() =>
        Assert.Empty(Plan(Base(), Local(size: 10, mtime: 999, hydrated: false), null));
}
