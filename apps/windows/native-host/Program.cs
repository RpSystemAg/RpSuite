using System;
using System.Collections.Generic;
using System.IO;
using System.Net;
using System.Net.Http;
using System.Reflection;
using System.Text;
using System.Text.RegularExpressions;
using System.Web.Script.Serialization;

[assembly: AssemblyTitle("RpSuite Native Messaging Host")]
[assembly: AssemblyFileVersion("3.1.0.83")]
[assembly: AssemblyVersion("3.1.0.83")]

internal static class Program
{
    internal const string ExtensionId = "ocpopmjnfhmpbijhghggejdohfakfkpg";
    private const string Origin = "chrome-extension://" + ExtensionId + "/";
    private const int MaxRequest = 16 * 1024;
    private const int MaxResponse = 1024 * 1024;
    private static readonly Encoding Utf8 = new UTF8Encoding(false, true);
    private static readonly JavaScriptSerializer Json = new JavaScriptSerializer
    {
        MaxJsonLength = MaxResponse,
        RecursionLimit = 24
    };

    private static int Main(string[] args)
    {
        if (args.Length == 0 || !string.Equals(args[0], Origin, StringComparison.Ordinal))
            return 2;

        using (var input = Console.OpenStandardInput())
        using (var output = Console.OpenStandardOutput())
        using (var client = new HttpClient(new HttpClientHandler
        {
            UseProxy = false,
            UseCookies = false,
            AllowAutoRedirect = false
        }))
        {
            client.Timeout = TimeSpan.FromSeconds(25);
            client.MaxResponseContentBufferSize = MaxResponse;
            try
            {
                using (var reader = new BinaryReader(input, Utf8))
                using (var writer = new BinaryWriter(output, Utf8))
                {
                    while (true)
                    {
                        byte[] header = reader.ReadBytes(4);
                        if (header.Length == 0)
                            return 0;
                        if (header.Length != 4)
                            return 3;

                        uint length = BitConverter.ToUInt32(header, 0);
                        if (length == 0 || length > MaxRequest)
                            return 3;
                        byte[] bytes = reader.ReadBytes((int)length);
                        if (bytes.Length != length)
                            return 3;

                        byte[] reply = Utf8.GetBytes(Json.Serialize(Bootstrap(client, bytes)));
                        if (reply.Length > MaxResponse)
                            return 3;
                        writer.Write(reply.Length);
                        writer.Write(reply);
                        writer.Flush();
                    }
                }
            }
            catch (IOException)
            {
                return 3;
            }
        }
    }

    private static object Bootstrap(HttpClient client, byte[] bytes)
    {
        Dictionary<string, object> message;
        try
        {
            message = Json.Deserialize<Dictionary<string, object>>(Utf8.GetString(bytes));
        }
        catch (ArgumentException)
        {
            return Error("native_invalid_json");
        }
        catch (InvalidOperationException)
        {
            return Error("native_invalid_json");
        }

        Guid profile;
        if (GetString(message, "type") != "bootstrap" ||
            GetString(message, "extension_id") != ExtensionId ||
            !Guid.TryParseExact(GetString(message, "profile_instance_id"), "D", out profile))
            return Error("native_invalid_bootstrap");

        string secretPath = Path.Combine(
            Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
            "RpSuite", "M11-Isolated", "state", "native-host-secret.txt");
        string secret;
        try
        {
            using (var stream = new FileStream(secretPath, FileMode.Open, FileAccess.Read, FileShare.Read | FileShare.Delete))
            {
                if (stream.Length > 256)
                    return Error("native_secret_invalid");
                using (var reader = new StreamReader(stream, Utf8))
                    secret = reader.ReadToEnd().Trim();
            }
        }
        catch (IOException)
        {
            return Error("local_agent_not_ready");
        }
        catch (UnauthorizedAccessException)
        {
            return Error("native_secret_unavailable");
        }
        catch (DecoderFallbackException)
        {
            return Error("native_secret_invalid");
        }
        if (!Regex.IsMatch(secret, @"\A[A-Za-z0-9_-]{48,128}\z"))
            return Error("native_secret_invalid");

        var body = new { origin = Origin, message };
        try
        {
            using (var request = new HttpRequestMessage(HttpMethod.Post, "http://127.0.0.1:19487/browser/native"))
            {
                request.Headers.Add("X-RP-Native-Host-Secret", secret);
                request.Content = new StringContent(Json.Serialize(body), Utf8, "application/json");
                using (var response = client.SendAsync(request).GetAwaiter().GetResult())
                {
                    if (response.StatusCode == HttpStatusCode.Forbidden)
                        return Error("native_host_auth_failed");
                    if (!response.IsSuccessStatusCode)
                        return Error("native_bootstrap_failed");

                    var result = Json.Deserialize<Dictionary<string, object>>(
                        response.Content.ReadAsStringAsync().GetAwaiter().GetResult());
                    Uri socket;
                    if (result == null ||
                        !Uri.TryCreate(GetString(result, "extension_ws_url"), UriKind.Absolute, out socket) ||
                        socket.Scheme != "ws" || socket.Host != "127.0.0.1" || socket.Port != 19487 ||
                        socket.UserInfo.Length != 0 || socket.Fragment.Length != 0 ||
                        !socket.AbsolutePath.StartsWith("/browser-bridge/extension/", StringComparison.Ordinal))
                        return Error("native_invalid_agent_response");
                    result.Remove("cdp_ws_url");
                    return result;
                }
            }
        }
        catch (HttpRequestException)
        {
            return Error("local_agent_unreachable");
        }
        catch (OperationCanceledException)
        {
            return Error("native_agent_timeout");
        }
        catch (ArgumentException)
        {
            return Error("native_invalid_agent_response");
        }
        catch (InvalidOperationException)
        {
            return Error("native_invalid_agent_response");
        }
    }

    private static object Error(string code)
    {
        return new { ok = false, code };
    }

    private static string GetString(Dictionary<string, object> message, string key)
    {
        object value;
        return message != null && message.TryGetValue(key, out value) ? value as string : null;
    }
}
