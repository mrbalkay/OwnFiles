using System.Reflection;
using System.Text.RegularExpressions;

namespace Own.Core.Tests.Sync;

/// <summary>Kalıcı silme (purge) istemcide hiçbir yerde bulunmaz: yalnız <c>nodes/trash</c>.</summary>
public class NoPurgeTests
{
    [Fact]
    public void ApiClient_HasNoPurgeOrEmptyTrashMethod()
    {
        var names = typeof(Own.Core.Api.ApiClient).GetMethods(BindingFlags.Public | BindingFlags.NonPublic | BindingFlags.Instance | BindingFlags.Static)
            .Select(m => m.Name.ToLowerInvariant());
        Assert.DoesNotContain(names, n => n.Contains("purge") || n.Contains("emptytrash") || n.Contains("delete"));
    }

    [Fact]
    public void Source_HasNoPurgeEndpoint()
    {
        var dir = FindCoreSource();
        var offenders = Directory.EnumerateFiles(dir, "*.cs", SearchOption.AllDirectories)
            .Where(f => !f.Contains($"{Path.DirectorySeparatorChar}obj{Path.DirectorySeparatorChar}"))
            .Where(f => Regex.IsMatch(File.ReadAllText(f), @"nodes/purge|trash/empty|HttpMethod\.Delete", RegexOptions.IgnoreCase))
            .ToList();
        Assert.Empty(offenders);
    }

    private static string FindCoreSource()
    {
        var d = new DirectoryInfo(AppContext.BaseDirectory);
        while (d is not null && !Directory.Exists(Path.Combine(d.FullName, "src", "Own.Core"))) d = d.Parent;
        Assert.NotNull(d);
        return Path.Combine(d!.FullName, "src", "Own.Core");
    }
}
