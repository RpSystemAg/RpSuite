using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Net;
using System.Runtime.InteropServices;
using System.Threading;
using System.Threading.Tasks;
using System.Web.Script.Serialization;
using System.Windows.Forms;
using Microsoft.Win32;

internal static class Program
{
	private const string Health = "http://127.0.0.1:19487/health";

	private const string Home = "http://127.0.0.1:19487/";

	private static Mutex GuiMutex;

	private static string ApplicationFolder => AppDomain.CurrentDomain.BaseDirectory;

	private static bool HasDesktopLayout =>
		Directory.Exists(Path.Combine(ApplicationFolder, "Dipendenze"));

	private static string Folder => HasDesktopLayout
		? Path.Combine(ApplicationFolder, "Dipendenze")
		: ApplicationFolder;

	[DllImport("user32.dll")]
	private static extern bool ShowWindow(IntPtr handle, int command);

	[DllImport("user32.dll")]
	private static extern bool SetForegroundWindow(IntPtr handle);

	private static void FocusExistingWindow()
	{
		int id = Process.GetCurrentProcess().Id;
		Process[] processesByName = Process.GetProcessesByName(Process.GetCurrentProcess().ProcessName);
		foreach (Process process in processesByName)
		{
			if (process.Id == id)
			{
				continue;
			}
			try
			{
				if (!string.Equals(process.MainModule.FileName, Application.ExecutablePath, StringComparison.OrdinalIgnoreCase) || process.MainWindowHandle == IntPtr.Zero)
				{
					continue;
				}
				ShowWindow(process.MainWindowHandle, 9);
				SetForegroundWindow(process.MainWindowHandle);
				break;
			}
			catch
			{
			}
		}
	}

	private static string ResolveMcpUrl()
	{
		string text = Path.Combine(Folder, "runtime\\windows-x64-3.15.2\\python.exe");
		string text2 = Path.Combine(Folder, "McpLink.py");
		if (!File.Exists(text) || !File.Exists(text2))
		{
			throw new IOException("Modulo MCP mancante: reinstallare RpSuite.");
		}
		ProcessStartInfo processStartInfo = new ProcessStartInfo(text);
		processStartInfo.Arguments = "-I -B \"" + text2 + "\"";
		processStartInfo.WorkingDirectory = Folder;
		processStartInfo.UseShellExecute = false;
		processStartInfo.CreateNoWindow = true;
		processStartInfo.RedirectStandardOutput = true;
		processStartInfo.RedirectStandardError = true;
		using Process process = Process.Start(processStartInfo);
		if (!process.WaitForExit(14000))
		{
			try
			{
				process.Kill();
			}
			catch
			{
			}
			throw new TimeoutException("Verifica URL MCP scaduta.");
		}
		string text3 = process.StandardOutput.ReadToEnd().Trim();
		if (process.ExitCode != 0 || !text3.StartsWith("https://", StringComparison.OrdinalIgnoreCase) || !Uri.IsWellFormedUriString(text3, UriKind.Absolute))
		{
			throw new InvalidOperationException("URL MCP non disponibile: verificare prima l'associazione WordPress e la connessione HTTPS.");
		}
		return text3;
	}

	private static bool IsReady(out string status)
	{
		status = "";
		try
		{
			HttpWebRequest httpWebRequest = (HttpWebRequest)WebRequest.Create("http://127.0.0.1:19487/health");
			httpWebRequest.Timeout = 2500;
			httpWebRequest.ReadWriteTimeout = 2500;
			httpWebRequest.Proxy = null;
			httpWebRequest.AllowAutoRedirect = false;
			using HttpWebResponse httpWebResponse = (HttpWebResponse)httpWebRequest.GetResponse();
			using StreamReader streamReader = new StreamReader(httpWebResponse.GetResponseStream());
			string input = streamReader.ReadToEnd();
			if (!(new JavaScriptSerializer().DeserializeObject(input) is Dictionary<string, object> dictionary) || !dictionary.TryGetValue("component", out object component) || !Equals(component, "rp_local_agent") || !dictionary.ContainsKey("ok") || !(dictionary["ok"] is bool) || !(bool)dictionary["ok"])
			{
				status = "Local Agent non pronto";
				return false;
			}
			bool flag = dictionary.ContainsKey("wordpress_paired") && dictionary["wordpress_paired"] is bool && (bool)dictionary["wordpress_paired"];
			string wordpress = flag ? "associazione salvata, connessione da verificare" : "da configurare";
			if (flag && dictionary.TryGetValue("wordpress", out object detail) && detail is Dictionary<string, object> wp)
			{
				wp.TryGetValue("state", out object state);
				wordpress = (state as string) switch
				{
					"poll_confirmed" => "coda raggiungibile",
					"device_confirmed" => "heartbeat ricevuto",
					"access_denied" => "accesso negato, verificare associazione",
					"unreachable" => "connessione fallita, nuovo tentativo automatico",
					"invalid_response" => "risposta non valida",
					"stale" => "ultimo contatto scaduto",
					_ => wordpress
				};
				if (!wp.TryGetValue("worker_running", out object running) || !Equals(running, true))
					wordpress += " (worker fermo)";
				else if (wp.TryGetValue("busy", out object busy) && Equals(busy, true))
					wordpress += " (occupato)";
				if (wp.TryGetValue("last_completion_age_seconds", out object seconds) && seconds is int age)
					wordpress += "\nUltimo comando confermato da WordPress " + age + " s fa";
			}
			int num = 0;
			if (dictionary.ContainsKey("browser_bridge") && dictionary["browser_bridge"] is Dictionary<string, object> dictionary2 && dictionary2.ContainsKey("connected_sessions"))
			{
				num = Convert.ToInt32(dictionary2["connected_sessions"]);
			}
			status = "Local M11 online (porta 19487)\nWordPress: " + wordpress + "\nEstensione Chrome: " + ((num > 0) ? ("collegata (" + num + " sessioni)") : "in attesa della connessione browser");
			return true;
		}
		catch (Exception ex)
		{
			status = "Local non disponibile: " + ex.Message;
			return false;
		}
	}

	private static void LaunchLocal()
	{
		string text = Path.Combine(Folder, "runtime\\windows-x64-3.15.2\\pythonw.exe");
		if (!File.Exists(text) || !File.Exists(Path.Combine(Folder, "rp_local_agent\\main.py")))
		{
			throw new IOException("Runtime Python senza console mancante: reinstallare RpSuite.");
		}
		string path = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "RpSuite\\M11-Isolated");
		string text2 = Path.Combine(path, "state");
		string text3 = Path.Combine(path, "workspace");
		Directory.CreateDirectory(text2);
		Directory.CreateDirectory(text3);
		ProcessStartInfo processStartInfo = new ProcessStartInfo(text);
		processStartInfo.Arguments = "-B -c \"import os,sys;sys.path.insert(0,os.getcwd());from rp_local_agent.main import run;raise SystemExit(run())\"";
		processStartInfo.WorkingDirectory = Folder;
		processStartInfo.UseShellExecute = false;
		processStartInfo.CreateNoWindow = true;
		processStartInfo.WindowStyle = ProcessWindowStyle.Hidden;
		processStartInfo.EnvironmentVariables["RPSUITE_PORT"] = "19487";
		processStartInfo.EnvironmentVariables["RPSUITE_STATE_ROOT"] = text2;
		processStartInfo.EnvironmentVariables["RPSUITE_ALLOWED_ROOT"] = text3;
		Process.Start(processStartInfo);
	}

	private static string FindChromeExecutable()
	{
		List<string> list = new List<string>();
		string[] array = new string[2] { "HKEY_CURRENT_USER\\Software\\Microsoft\\Windows\\CurrentVersion\\App Paths\\chrome.exe", "HKEY_LOCAL_MACHINE\\Software\\Microsoft\\Windows\\CurrentVersion\\App Paths\\chrome.exe" };
		foreach (string keyName in array)
		{
			try
			{
				string text = Registry.GetValue(keyName, "", null) as string;
				if (!string.IsNullOrWhiteSpace(text))
				{
					list.Add(text.Trim('"'));
				}
			}
			catch
			{
			}
		}
		string[] array2 = new string[3]
		{
			Environment.GetFolderPath(Environment.SpecialFolder.ProgramFiles),
			Environment.GetFolderPath(Environment.SpecialFolder.ProgramFilesX86),
			Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData)
		};
		foreach (string text2 in array2)
		{
			if (!string.IsNullOrWhiteSpace(text2))
			{
				list.Add(Path.Combine(text2, "Google\\Chrome\\Application\\chrome.exe"));
			}
		}
		foreach (string item in list)
		{
			if (File.Exists(item))
			{
				return item;
			}
		}
		return null;
	}

	private static void OpenChromeExtensions()
	{
		string text = Path.Combine(ApplicationFolder, "BrowserExtension");
		if (!File.Exists(Path.Combine(text, "manifest.json")))
		{
			throw new IOException("I file dell'estensione Chrome non sono presenti. Reinstallare RpSuite.");
		}
		bool flag = true;
		try
		{
			Clipboard.SetText(text);
		}
		catch
		{
			flag = false;
		}
		string text2 = FindChromeExecutable();
		if (text2 != null)
		{
			try
			{
				ProcessStartInfo processStartInfo = new ProcessStartInfo(text2);
				processStartInfo.Arguments = "chrome://extensions/";
				processStartInfo.UseShellExecute = true;
				ProcessStartInfo startInfo = processStartInfo;
				Process.Start(startInfo);
			}
			catch (Exception ex)
			{
				MessageBox.Show("Chrome non si e' aperto automaticamente: " + ex.Message + "\nApri Chrome nel profilo che vuoi collegare e digita chrome://extensions/", "RpSuite - Estensione Chrome");
			}
		}
		else
		{
			MessageBox.Show("Chrome non risulta installato. Installa Google Chrome, poi apri chrome://extensions/ nel profilo desiderato.", "RpSuite - Chrome non disponibile");
		}
		MessageBox.Show("1. Seleziona in Chrome il profilo che vuoi collegare a RpSuite.\n2. Apri chrome://extensions/ e attiva Modalità sviluppatore (gratuita).\n3. Seleziona Carica estensione non pacchettizzata.\n4. Seleziona la cartella:\n" + text + "\n\n" + (flag ? "Il percorso e' stato copiato negli appunti.\n" : "Copia manualmente il percorso qui sopra.\n") + "Non e' richiesto alcun account sviluppatore Chrome e non serve il Web Store.\nIl Local riconosce automaticamente l'estensione dopo il caricamento.", "RpSuite - Collega estensione Chrome");
	}

	private static void OpenWordPressZip()
	{
		string text = HasDesktopLayout
			? Path.Combine(ApplicationFolder, "RpSuite-WordPress.zip")
			: Path.Combine(ApplicationFolder, "Resources", "RpSuite-WordPress.zip");
		if (!File.Exists(text))
		{
			throw new IOException("ZIP del plugin WordPress mancante: reinstallare RpSuite.");
		}
		bool flag = true;
		try
		{
			Clipboard.SetText(text);
		}
		catch
		{
			flag = false;
		}
		try
		{
			ProcessStartInfo processStartInfo = new ProcessStartInfo("explorer.exe", "/select," + '"' + text + '"');
			processStartInfo.UseShellExecute = true;
			Process.Start(processStartInfo);
		}
		catch
		{
		}
		MessageBox.Show("In WordPress apri Plugin > Aggiungi plugin > Carica plugin.\nSeleziona lo ZIP incluso nel setup:\n" + text + "\n\n" + (flag ? "Il percorso e' stato copiato negli appunti.\n" : "Copia manualmente il percorso qui sopra.\n") + "Dopo l'attivazione, apri Strumenti > PR STUDIO e premi Ping - Collega RpSuite.", "RpSuite - Installa plugin WordPress");
	}

	[STAThread]
	private static int Main(string[] args)
	{
		if (args.Length > 0 && (args[0] == "--embedded-powershell" ||
			args[0] == "--embedded-powershell-command" || args[0] == "--embedded-powershell-session"))
		{
			return EmbeddedPowerShell.Run(args);
		}
		if (args.Length > 0 && args[0] == "--mcp-link")
		{
			try
			{
				Console.WriteLine(ResolveMcpUrl());
				return 0;
			}
			catch (Exception ex)
			{
				Console.Error.WriteLine(ex.Message);
				return 3;
			}
		}
		if (args.Length > 0 && args[0] == "--probe")
		{
			string status;
			bool flag = IsReady(out status);
			Console.WriteLine((flag ? "OK: " : "DOWN: ") + status.Replace("\n", " | "));
			if (!flag)
			{
				return 2;
			}
			return 0;
		}
		string mutexName = HasDesktopLayout ? "Local\\RpSuiteDesktopGui19487" : "Local\\RpSuiteM11Gui19487";
		GuiMutex = new Mutex(initiallyOwned: true, mutexName, out var createdNew);
		if (!createdNew)
		{
			GuiMutex.Dispose();
			FocusExistingWindow();
			return 0;
		}
		Application.EnableVisualStyles();
		Application.SetCompatibleTextRenderingDefault(defaultValue: false);
		Form ui = new Form();
		ui.Text = "RpSuite M11 - Local Agent";
		ui.Icon = Icon.ExtractAssociatedIcon(Application.ExecutablePath);
		ui.StartPosition = FormStartPosition.CenterScreen;
		ui.Size = new Size(655, 353);
		ui.MinimumSize = new Size(655, 353);
		ui.MaximumSize = new Size(655, 353);
		ui.MaximizeBox = false;
		Label label = new Label();
		label.Text = "RpSuite M11 - Local Agent";
		label.Left = 20;
		label.Top = 17;
		label.Width = 605;
		label.Height = 37;
		label.Font = new Font("Segoe UI", 16f, FontStyle.Bold);
		Label label2 = label;
		Label info = new Label
		{
			Text = "Verifica del Local Agent in corso...",
			Left = 20,
			Top = 61,
			Width = 610,
			Height = 102,
			Font = new Font("Segoe UI", 10f)
		};
		Button panel = new Button
		{
			Text = "Copia URL MCP ChatGPT",
			Left = 20,
			Top = 181,
			Width = 228,
			Height = 39,
			Enabled = false
		};
		Button refresh = new Button
		{
			Text = "Verifica / riavvia",
			Left = 259,
			Top = 181,
			Width = 174,
			Height = 39
		};
		Button button = new Button();
		button.Text = "Estensione Chrome";
		button.Left = 443;
		button.Top = 181;
		button.Width = 170;
		button.Height = 39;
		Button button2 = button;
		Button button3 = new Button();
		button3.Text = "Plugin WordPress";
		button3.Left = 20;
		button3.Top = 231;
		button3.Width = 228;
		button3.Height = 39;
		Button button4 = button3;
		Label label3 = new Label();
		label3.Text = "Servizio M11: 127.0.0.1:19487 • Nessun pairing ripetuto per WordPress";
		label3.Left = 20;
		label3.Top = 287;
		label3.Width = 590;
		label3.Height = 26;
		label3.Font = new Font("Segoe UI", 8f);
		Label label4 = label3;
		ui.Controls.AddRange(new Control[7] { label2, info, panel, refresh, button2, button4, label4 });
		panel.Click += async delegate
		{
			panel.Enabled = false;
			try
			{
				int num = default(int);
				_ = num;
				_ = 0;
				try
				{
					Clipboard.SetText(await Task.Run(() => ResolveMcpUrl()));
					MessageBox.Show("URL MCP copiato negli appunti.\nLa connessione ChatGPT richiede autorizzazione OAuth sul sito WordPress.", "RpSuite MCP");
				}
				catch (Exception ex2)
				{
					MessageBox.Show(ex2.Message, "RpSuite MCP");
				}
			}
			finally
			{
				panel.Enabled = true;
			}
		};
		button2.Click += delegate
		{
			try
			{
				OpenChromeExtensions();
			}
			catch (Exception ex2)
			{
				MessageBox.Show(ex2.Message);
			}
		};
		button4.Click += delegate
		{
			try
			{
				OpenWordPressZip();
			}
			catch (Exception ex2)
			{
				MessageBox.Show(ex2.Message);
			}
		};
		bool working = false;
		bool started = false;
		Action check = null;
		check = async delegate
		{
			if (working || ui.IsDisposed)
			{
				return;
			}
			working = true;
			refresh.Enabled = false;
			try
			{
				string s = "";
				bool ready = await Task.Run(() => IsReady(out s));
				if (!ready && !started)
				{
					started = true;
					info.Text = "Avvio del Local Agent M11...";
					try
					{
						LaunchLocal();
					}
					catch (Exception ex2)
					{
						info.Text = "ERRORE: " + ex2.Message;
						return;
					}
					for (int i = 0; i < 30; i++)
					{
						if (ready)
						{
							break;
						}
						await Task.Delay(500);
						ready = await Task.Run(() => IsReady(out s));
					}
				}
				info.Text = s;
				info.ForeColor = (ready ? Color.DarkGreen : Color.DarkRed);
				panel.Enabled = ready;
			}
			finally
			{
				working = false;
				refresh.Enabled = true;
			}
		};
		refresh.Click += delegate
		{
			started = false;
			check();
		};
		ui.Shown += delegate
		{
			check();
		};
		System.Windows.Forms.Timer timer = new System.Windows.Forms.Timer();
		timer.Interval = 3500;
		timer.Tick += delegate
		{
			check();
		};
		timer.Start();
		try
		{
			Application.Run(ui);
		}
		finally
		{
			timer.Stop();
			timer.Dispose();
			GuiMutex.ReleaseMutex();
			GuiMutex.Dispose();
		}
		return 0;
	}
}
