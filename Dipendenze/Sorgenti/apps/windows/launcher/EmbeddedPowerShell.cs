using System;
using System.IO;
using System.Management.Automation;
using System.Management.Automation.Language;
using System.Management.Automation.Runspaces;
using System.Text;

internal static class EmbeddedPowerShell
{
    private const int MaxScriptChars = 1024 * 1024;

    internal static int Run(string[] args)
    {
        var utf8 = new UTF8Encoding(false, true);
        using (var input = new StreamReader(Console.OpenStandardInput(), utf8))
        using (var output = new StreamWriter(Console.OpenStandardOutput(), utf8) { AutoFlush = true })
        using (var errors = new StreamWriter(Console.OpenStandardError(), utf8) { AutoFlush = true })
        {
            try
            {
                using (var runspace = RunspaceFactory.CreateRunspace(InitialSessionState.CreateDefault2()))
                {
                    runspace.ApartmentState = System.Threading.ApartmentState.STA;
                    runspace.ThreadOptions = PSThreadOptions.ReuseThread;
                    runspace.Open();
                    runspace.SessionStateProxy.Path.SetLocation(Environment.CurrentDirectory);
                    switch (args[0])
                    {
                        case "--embedded-powershell":
                            var buffer = new char[MaxScriptChars + 1];
                            int size = input.ReadBlock(buffer, 0, buffer.Length);
                            if (size > MaxScriptChars) throw new ArgumentException("PowerShell script exceeds the input limit.");
                            return Invoke(runspace, new string(buffer, 0, size), output, errors);
                        case "--embedded-powershell-command":
                            if (args.Length != 2 || args[1].Length > MaxScriptChars)
                                throw new ArgumentException("Invalid PowerShell command.");
                            return Invoke(runspace, args[1], output, errors);
                        case "--embedded-powershell-session":
                            return RunSession(runspace, input, output, errors);
                        default:
                            throw new ArgumentException("Unknown PowerShell host mode.");
                    }
                }
            }
            catch (Exception error)
            {
                errors.WriteLine(error.GetBaseException().Message);
                return 1;
            }
        }
    }

    private static int Invoke(Runspace runspace, string script, TextWriter output, TextWriter errors)
    {
        if (string.IsNullOrWhiteSpace(script)) return 0;
        using (var pipeline = PowerShell.Create())
        using (var inbox = new PSDataCollection<PSObject>())
        using (var rows = new PSDataCollection<PSObject>())
        {
            pipeline.Runspace = runspace;
            pipeline.AddScript(script, useLocalScope: false).AddCommand("Out-String").AddParameter("Stream");
            inbox.Complete();
            rows.DataAdded += (sender, args) =>
            {
                foreach (PSObject row in rows.ReadAll()) output.WriteLine(row);
            };
            pipeline.Streams.Error.DataAdded += (sender, args) => errors.WriteLine(pipeline.Streams.Error[args.Index]);
            pipeline.Streams.Warning.DataAdded += (sender, args) => errors.WriteLine("WARNING: " + pipeline.Streams.Warning[args.Index].Message);
            pipeline.Streams.Information.DataAdded += (sender, args) => output.WriteLine(pipeline.Streams.Information[args.Index].MessageData);
            try
            {
                pipeline.EndInvoke(pipeline.BeginInvoke<PSObject, PSObject>(inbox, rows));
                return pipeline.HadErrors ? 1 : 0;
            }
            catch (RuntimeException error)
            {
                errors.WriteLine(error.Message);
                return 1;
            }
        }
    }

    private static int RunSession(Runspace runspace, TextReader input, TextWriter output, TextWriter errors)
    {
        var command = new StringBuilder();
        string line;
        int status = 0;
        while ((line = input.ReadLine()) != null)
        {
            if (command.Length == 0 && line.Trim().Equals("exit", StringComparison.OrdinalIgnoreCase)) break;
            if (command.Length + line.Length + 2 > MaxScriptChars)
                throw new ArgumentException("PowerShell script exceeds the input limit.");
            command.AppendLine(line);
            string script = command.ToString();
            Parser.ParseInput(script, out _, out ParseError[] parseErrors);
            if (Array.Exists(parseErrors, error => error.IncompleteInput)) continue;
            status = Invoke(runspace, script, output, errors);
            command.Clear();
        }
        if (command.Length != 0)
        {
            errors.WriteLine("Incomplete PowerShell input.");
            return 1;
        }
        return status;
    }
}
