using System.Globalization;
using System.Net;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json.Nodes;
using System.Text.RegularExpressions;

namespace Own.Core.Tests.Fakes;

/// <summary>
/// Motor testleri için bellek içi sahte OwnFiles sunucusu: düğümler, değişiklik akışı, klasör/ad/taşıma, çöp, yükleme ve
/// içerik. Kalıcı silme yoktur (çöpe atılan düğüm <c>trashed_at</c> ile kalır).
/// </summary>
public sealed partial class FakeServer
{
    public sealed class Node
    {
        public required string Id;
        public string? Parent;
        public required string Kind;
        public required string Name;
        public long Version = 1;
        public byte[] Content = [];
        public bool Trashed;
        public string Access = "owner";
        public string Sha => Convert.ToHexStringLower(SHA256.HashData(Content));
    }

    private readonly Dictionary<string, Node> _nodes = [];
    private readonly List<(long Seq, string Id, string Op)> _log = [];
    private readonly Dictionary<string, (string? Parent, string Name, string? Target, long Size, MemoryStream Data)> _uploads = [];
    private int _nextId = 1;
    public bool Unauthorized { get; set; }
    public List<string> Calls { get; } = [];

    public FakeHandler Handler => new(Handle);
    public long Seq => _log.Count == 0 ? 0 : _log[^1].Seq;

    public IReadOnlyCollection<Node> Nodes => _nodes.Values;
    public Node Get(string id) => _nodes[id];
    public Node? Find(string name) => _nodes.Values.FirstOrDefault(n => n.Name == name && !n.Trashed);

    public string AddFolder(string name, string? parent = null) => Add(new Node { Id = NewId(), Parent = parent, Kind = "folder", Name = name }, "create");

    public string AddFile(string name, string content, string? parent = null) =>
        Add(new Node { Id = NewId(), Parent = parent, Kind = "file", Name = name, Content = Encoding.UTF8.GetBytes(content) }, "create");

    public void Trash(string id)
    {
        _nodes[id].Trashed = true;
        Log(id, "trash");
    }

    public void Rename(string id, string name)
    {
        _nodes[id].Name = name;
        _nodes[id].Version++;
        Log(id, "rename");
    }

    public void Write(string id, string content)
    {
        _nodes[id].Content = Encoding.UTF8.GetBytes(content);
        _nodes[id].Version++;
        Log(id, "update");
    }

    private string NewId() => "n" + _nextId++;

    private string Add(Node n, string op)
    {
        _nodes[n.Id] = n;
        Log(n.Id, op);
        return n.Id;
    }

    private void Log(string id, string op) => _log.Add((Seq + 1, id, op));

    private bool Alive(Node n) => !n.Trashed && (n.Parent is null || _nodes.TryGetValue(n.Parent, out var p) && Alive(p));

    private string NodeJson(Node n) =>
        TestApi.Node(n.Id, n.Name, n.Parent, n.Kind, n.Version, n.Kind == "file" ? n.Sha : null, n.Content.Length, n.Access,
            n.Trashed ? "2026-12-05T10:00:00Z" : null);

    private static HttpResponseMessage Ok(string json, int status = 200) => FakeHandler.Json(status, json);

    [GeneratedRegex("^/api/v1/(.*)$")]
    private static partial Regex Api();

    private HttpResponseMessage Handle(HttpRequestMessage req, byte[] body)
    {
        var path = Api().Match(req.RequestUri!.AbsolutePath).Groups[1].Value;
        var q = System.Web.HttpUtility.ParseQueryString(req.RequestUri.Query);
        var m = req.Method.Method;
        Calls.Add(m + " " + path);
        if (Unauthorized) return FakeHandler.Error(401, "unauthorized");
        JsonObject? json = body.Length > 0 && req.Content?.Headers.ContentType?.MediaType == "application/json"
            ? JsonNode.Parse(body)!.AsObject() : null;

        switch (m, path)
        {
            case ("GET", "changes/wait"):
            {
                var c = long.Parse(q["cursor"]!, CultureInfo.InvariantCulture);
                return Ok($$"""{"changed":{{(Seq > c ? "true" : "false")}},"cursor":{{Seq}}}""");
            }
            case ("GET", "changes"):
            {
                var c = long.Parse(q["cursor"]!, CultureInfo.InvariantCulture);
                var rows = _log.Where(r => r.Seq > c).Select(r =>
                {
                    var n = _nodes[r.Id];
                    var node = Alive(n) ? NodeJson(n) : "null";
                    return $$"""{"seq":{{r.Seq}},"node_id":"{{r.Id}}","op":"{{r.Op}}","at":"2026-12-05T10:00:00Z","subtree":false,"node":{{node}}}""";
                });
                return Ok($$"""{"changes":[{{string.Join(",", rows)}}],"cursor":{{Seq}},"more":false}""");
            }
            case ("GET", "nodes"):
            {
                var parent = q["parent"] == "root" ? null : q["parent"];
                var kids = _nodes.Values.Where(n => n.Parent == parent && !n.Trashed).Select(NodeJson);
                return Ok($$"""{"folder":null,"nodes":[{{string.Join(",", kids)}}]}""");
            }
            case ("GET", "shared-with-me"):
                return Ok("""{"nodes":[]}""");
            case ("POST", "folders"):
            {
                var id = AddFolder((string)json!["name"]!, (string?)json["parent_id"]);
                return Ok($$"""{"node":{{NodeJson(_nodes[id])}},"path":null}""", 201);
            }
            case ("POST", "nodes/trash"):
            {
                var done = new List<string>();
                foreach (var idNode in json!["ids"]!.AsArray())
                {
                    var id = (string)idNode!;
                    Trash(id);
                    done.Add(NodeJson(_nodes[id]));
                }
                return Ok($$"""{"done":[{{string.Join(",", done)}}],"failed":[]}""");
            }
            case ("POST", "uploads"):
            {
                var id = "u" + (_uploads.Count + 1);
                _uploads[id] = ((string?)json!["parent_id"], (string)json["filename"]!, (string?)json["target_node_id"],
                    (long)json["size"]!, new MemoryStream());
                return Ok($$"""{"id":"{{id}}","chunk_size":52428800,"received":0}""", 201);
            }
        }

        if (path.StartsWith("uploads/", StringComparison.Ordinal))
        {
            var id = path["uploads/".Length..];
            if (id.EndsWith("/complete", StringComparison.Ordinal)) id = id[..^"/complete".Length];
            var u = _uploads[id];
            if (m == "GET") return Ok($$"""{"received":{{u.Data.Length}}}""");
            if (m == "PUT")
            {
                u.Data.Write(body);
                if (q["complete"] != "1" || u.Data.Length < u.Size) return Ok($$"""{"received":{{u.Data.Length}}}""");
            }
            string nodeId, status;
            if (u.Target is { } t)
            {
                _nodes[t].Content = u.Data.ToArray();
                _nodes[t].Version++;
                Log(t, "update");
                (nodeId, status) = (t, "versioned");
            }
            else
            {
                nodeId = Add(new Node { Id = NewId(), Parent = u.Parent, Kind = "file", Name = u.Name, Content = u.Data.ToArray() }, "create");
                status = "created";
            }
            var complete = $$"""{"status":"{{status}}","node":{{NodeJson(_nodes[nodeId])}}}""";
            return Ok(m == "PUT" ? $$"""{"received":{{u.Data.Length}},"complete":{{complete}}}""" : complete);
        }

        if (path.StartsWith("nodes/", StringComparison.Ordinal))
        {
            var rest = path["nodes/".Length..];
            if (rest.EndsWith("/content", StringComparison.Ordinal))
            {
                var n = _nodes[rest[..^"/content".Length]];
                var r = new HttpResponseMessage(HttpStatusCode.OK) { Content = new ByteArrayContent(n.Content) };
                r.Content.Headers.ContentLength = n.Content.Length;
                r.Headers.ETag = new System.Net.Http.Headers.EntityTagHeaderValue("\"" + n.Version + "\"");
                return r;
            }
            if (!_nodes.TryGetValue(rest, out var node)) return FakeHandler.Error(404, "not_found");
            if (m == "GET") return Ok($$"""{"node":{{NodeJson(node)}},"path":null}""");
            if (m == "PATCH")
            {
                if (json!["if_version"] is { } iv && (long)iv != node.Version) return FakeHandler.Error(409, "version_conflict");
                if (json["name"] is { } nm) node.Name = (string)nm!;
                if (json.ContainsKey("parent_id")) node.Parent = (string?)json["parent_id"];
                node.Version++;
                Log(node.Id, "move");
                return Ok($$"""{"node":{{NodeJson(node)}},"path":null}""");
            }
        }
        return FakeHandler.Error(500, "unexpected: " + m + " " + path);
    }
}
