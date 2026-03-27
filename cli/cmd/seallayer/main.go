package main

import (
	"bytes"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io"
	"net/http"
	"os"
	"strings"
	"time"
)

type apiClient struct {
	baseURL string
	client  *http.Client
}

func main() {
	baseURL := os.Getenv("SEALLAYER_API_BASE_URL")
	if strings.TrimSpace(baseURL) == "" {
		baseURL = "http://localhost:8080"
	}

	if len(os.Args) < 2 {
		usage()
		os.Exit(1)
	}
	cli := &apiClient{
		baseURL: strings.TrimRight(baseURL, "/"),
		client: &http.Client{
			Timeout: 15 * time.Second,
		},
	}
	cmd := os.Args[1]
	args := os.Args[2:]

	var err error
	switch cmd {
	case "health":
		err = runHealth(cli, args)
	case "status":
		err = runStatus(cli, args)
	case "seal-hash":
		err = runSealHash(cli, args)
	case "seal-file":
		err = runSealFile(cli, args)
	case "seal-text":
		err = runSealText(cli, args)
	default:
		usage()
		err = fmt.Errorf("unknown command: %s", cmd)
	}
	if err != nil {
		fmt.Fprintf(os.Stderr, "error: %v\n", err)
		os.Exit(1)
	}
}

func usage() {
	fmt.Println("seallayer <command>")
	fmt.Println("commands:")
	fmt.Println("  health")
	fmt.Println("  status <batch_id>")
	fmt.Println("  seal-hash <sha256> [--wait]")
	fmt.Println("  seal-file <path> [--wait]")
	fmt.Println("  seal-text <text|--stdin> [--wait]")
}

func runHealth(c *apiClient, _ []string) error {
	var out map[string]any
	if err := c.getJSON("/healthz", &out); err != nil {
		return err
	}
	return printJSON(out)
}

func runStatus(c *apiClient, args []string) error {
	if len(args) < 1 {
		return errors.New("status requires batch_id")
	}
	var out map[string]any
	if err := c.getJSON("/v1/status/"+args[0], &out); err != nil {
		return err
	}
	return printJSON(out)
}

func runSealHash(c *apiClient, args []string) error {
	fs := flag.NewFlagSet("seal-hash", flag.ContinueOnError)
	wait := fs.Bool("wait", false, "wait until batch completes")
	if err := fs.Parse(args); err != nil {
		return err
	}
	rest := fs.Args()
	if len(rest) < 1 {
		return errors.New("seal-hash requires sha256")
	}
	hash := strings.TrimSpace(rest[0])
	resp, err := c.sealHash(hash)
	if err != nil {
		return err
	}
	if *wait {
		merged, err := waitForCompletion(c, resp, 120*time.Second, 2*time.Second)
		if err != nil {
			return err
		}
		return printJSON(merged)
	}
	return printJSON(resp)
}

func runSealFile(c *apiClient, args []string) error {
	fs := flag.NewFlagSet("seal-file", flag.ContinueOnError)
	wait := fs.Bool("wait", false, "wait until batch completes")
	if err := fs.Parse(args); err != nil {
		return err
	}
	rest := fs.Args()
	if len(rest) < 1 {
		return errors.New("seal-file requires file path")
	}
	h, err := sha256File(rest[0])
	if err != nil {
		return err
	}
	resp, err := c.sealHash(h)
	if err != nil {
		return err
	}
	if *wait {
		merged, err := waitForCompletion(c, resp, 120*time.Second, 2*time.Second)
		if err != nil {
			return err
		}
		return printJSON(merged)
	}
	return printJSON(resp)
}

func runSealText(c *apiClient, args []string) error {
	fs := flag.NewFlagSet("seal-text", flag.ContinueOnError)
	wait := fs.Bool("wait", false, "wait until batch completes")
	fromStdin := fs.Bool("stdin", false, "read text from stdin")
	if err := fs.Parse(args); err != nil {
		return err
	}
	var text string
	if *fromStdin {
		b, err := io.ReadAll(os.Stdin)
		if err != nil {
			return err
		}
		text = string(b)
	} else {
		rest := fs.Args()
		if len(rest) < 1 {
			return errors.New("seal-text requires text argument or --stdin")
		}
		text = rest[0]
	}
	norm := strings.TrimSpace(text)
	if norm == "" {
		return errors.New("text cannot be empty after trim")
	}
	sum := sha256.Sum256([]byte(norm))
	hash := hex.EncodeToString(sum[:])
	resp, err := c.sealHash(hash)
	if err != nil {
		return err
	}
	if *wait {
		merged, err := waitForCompletion(c, resp, 120*time.Second, 2*time.Second)
		if err != nil {
			return err
		}
		return printJSON(merged)
	}
	return printJSON(resp)
}

func waitForCompletion(c *apiClient, sealResp map[string]any, timeout, pollEvery time.Duration) (map[string]any, error) {
	batchID, _ := sealResp["batch_id"].(string)
	if batchID == "" {
		return nil, errors.New("missing batch_id for wait")
	}
	deadline := time.Now().Add(timeout)
	for time.Now().Before(deadline) {
		var st map[string]any
		if err := c.getJSON("/v1/status/"+batchID, &st); err != nil {
			return nil, err
		}
		status, _ := st["status"].(string)
		if status == "pushed" {
			for k, v := range st {
				sealResp[k] = v
			}
			return sealResp, nil
		}
		if status == "failed" {
			return nil, fmt.Errorf("batch failed: %v", st)
		}
		time.Sleep(pollEvery)
	}
	return nil, fmt.Errorf("wait timeout for batch_id=%s", batchID)
}

func (c *apiClient) sealHash(contentHash string) (map[string]any, error) {
	body := map[string]any{"content_hash": contentHash}
	var resp map[string]any
	status, err := c.postJSON("/v1/seal", body, &resp)
	if err != nil {
		return nil, err
	}
	if status != 200 && status != 202 {
		return nil, fmt.Errorf("seal failed with status %d: %v", status, resp)
	}
	return resp, nil
}

func (c *apiClient) getJSON(path string, out any) error {
	req, err := http.NewRequest(http.MethodGet, c.baseURL+path, nil)
	if err != nil {
		return err
	}
	req.Header.Set("Accept", "application/json")
	res, err := c.client.Do(req)
	if err != nil {
		return err
	}
	defer res.Body.Close()
	return json.NewDecoder(res.Body).Decode(out)
}

func (c *apiClient) postJSON(path string, body any, out any) (int, error) {
	raw, err := json.Marshal(body)
	if err != nil {
		return 0, err
	}
	req, err := http.NewRequest(http.MethodPost, c.baseURL+path, bytes.NewReader(raw))
	if err != nil {
		return 0, err
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Accept", "application/json")
	res, err := c.client.Do(req)
	if err != nil {
		return 0, err
	}
	defer res.Body.Close()
	_ = json.NewDecoder(res.Body).Decode(out)
	return res.StatusCode, nil
}

func sha256File(path string) (string, error) {
	f, err := os.Open(path)
	if err != nil {
		return "", err
	}
	defer f.Close()
	h := sha256.New()
	if _, err := io.Copy(h, f); err != nil {
		return "", err
	}
	return hex.EncodeToString(h.Sum(nil)), nil
}

func printJSON(v any) error {
	b, err := json.MarshalIndent(v, "", "  ")
	if err != nil {
		return err
	}
	fmt.Println(string(b))
	return nil
}

