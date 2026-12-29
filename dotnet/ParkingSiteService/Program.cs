using System.Net.Http.Json;
using System.Text.Json;

// ParkingSiteService — simulates the C#/.NET Windows service that runs at a
// parking site: it receives ANPR camera reads and forwards them to the
// central PHP/Laravel API. If the connection is down, events are queued in
// a local file and retried on the next run (offline-first behaviour).
//
// Usage:
//   dotnet run -- "DXB D 11111" JLT 98.5
//   dotnet run -- --sync        (retry queued events)

var apiBase = Environment.GetEnvironmentVariable("PARKING_API") ?? "http://localhost:8080";
var queueFile = Path.Combine(AppContext.BaseDirectory, "offline-queue.json");
using var http = new HttpClient { Timeout = TimeSpan.FromSeconds(5) };

async Task<bool> SendAsync(object payload)
{
    try
    {
        var res = await http.PostAsJsonAsync($"{apiBase}/?api=entry", payload);
        var body = await res.Content.ReadAsStringAsync();
        Console.WriteLine($"API response: {body}");
        return res.IsSuccessStatusCode;
    }
    catch (Exception ex)
    {
        Console.WriteLine($"Connection failed ({ex.Message}). Queueing event locally.");
        return false;
    }
}

List<JsonElement> LoadQueue() =>
    File.Exists(queueFile)
        ? JsonSerializer.Deserialize<List<JsonElement>>(File.ReadAllText(queueFile)) ?? new()
        : new();

if (args.Length > 0 && args[0] == "--sync")
{
    var queue = LoadQueue();
    var remaining = new List<JsonElement>();
    foreach (var item in queue)
    {
        if (!await SendAsync(item)) remaining.Add(item);
    }
    File.WriteAllText(queueFile, JsonSerializer.Serialize(remaining));
    Console.WriteLine($"Sync done. {queue.Count - remaining.Count} sent, {remaining.Count} still queued.");
    return;
}

var plate = args.Length > 0 ? args[0] : "DXB D 11111";
var location = args.Length > 1 ? args[1] : "JLT"; // location NAME, not id (ids change after a reset)
var confidence = args.Length > 2 && double.TryParse(args[2], out var c) ? c : 98.5;

var payload = new { plate, location, confidence };
Console.WriteLine($"ANPR read: plate={plate} location={location} confidence={confidence}%");

if (!await SendAsync(payload))
{
    var queue = LoadQueue();
    queue.Add(JsonSerializer.SerializeToElement(payload));
    File.WriteAllText(queueFile, JsonSerializer.Serialize(queue));
    Console.WriteLine($"Queued. Run with --sync when the connection is back. Queue size: {queue.Count}");
}
