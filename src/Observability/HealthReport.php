<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

final class HealthReport
{
    public readonly string $status;

    /** healthy on a skipped optional check means non-failing, not verified availability. */
    public function __construct(
        public readonly string $name,
        public readonly bool $healthy,
        public readonly array $reasons=[],
        public readonly array $details=[],
        public readonly array $checks=[],
        ?string $status=null,
    ) {
        $this->status=$status??($healthy?'healthy':'unhealthy');
        if (!in_array($this->status,['healthy','unhealthy','skipped'],true)
            || ($this->status==='healthy'&&!$healthy)||($this->status==='unhealthy'&&$healthy)) {
            throw new \InvalidArgumentException('Invalid health report status.');
        }
    }

    public static function healthy(string $name,array $details=[]):self { return new self($name,true,[],$details); }
    public static function unhealthy(string $name,array $reasons,array $details=[]):self { return new self($name,false,array_values($reasons),$details); }
    public static function skipped(string $name):self { return new self($name,true,[],['status'=>'not_configured'],status:'skipped'); }

    /** Normalize an external check result at the public diagnostic boundary. */
    public static function safe(string $name,self $report):self
    {
        $budget=128;
        if (!self::isConsistent($report,$budget,0)) {
            return self::unhealthy($name,['check_invalid_response']);
        }
        // Select the health-specific fields before normalization. In
        // particular, never traverse a plugin's nested business state.
        $details=ObservationData::fields(array_intersect_key($report->details,array_flip([
            'graph_code','graph_version','graph_id','node_count','edge_count','root_count','root_node_id',
            'exception_class','duration_ms','latency_ms',
        ])));
        foreach (['node_count','edge_count','root_count','duration_ms','latency_ms'] as $field) {
            if (isset($details[$field])&&$details[$field]<0) unset($details[$field]);
        }
        $status=$report->details['status']??null;
        unset($details['status']);
        if (in_array($status,['not_configured','available','unavailable','active','inactive','invalid_response','checked'],true)) {
            $details['status']=$status;
        }
        // Exception class is useful, but arbitrary reason strings/messages
        // from plugins are not suitable for a public health report.
        $reasons=[];
        foreach ($report->reasons as $reason) {
            $reasons[]=in_array($reason,[
                'graph_has_no_nodes','graph_has_unreachable_nodes','graph_has_no_terminal_path','graph_invalid_root',
                'loader_unavailable','loader_identity_mismatch','session_persistence_error','session_persistence_unavailable',
                'scheduler_error','scheduler_inactive','check_failed','check_exception','check_not_configured',
                'check_invalid_response',
            ],true)?$reason:'check_failed';
            if (count($reasons)>=16) { break; }
        }
        return new self($name,$report->healthy,array_values(array_unique($reasons)),$details,status:$report->status);
    }

    /**
     * Verify the claimed outcome of bounded plugin aggregates, without
     * exporting their child names, reasons or details. This checks internal
     * consistency, not whether an arbitrary external provider is truthful.
     */
    private static function isConsistent(self $report,int &$budget,int $depth):bool
    {
        if (--$budget<0||$depth>8) return false;
        if ($report->healthy&&$report->reasons!==[]) return false;
        $detailStatus=$report->details['status']??null;
        if (in_array($detailStatus,['available','active','checked'],true)&&$report->status!=='healthy') return false;
        if (in_array($detailStatus,['unavailable','inactive','invalid_response'],true)&&$report->status!=='unhealthy') return false;
        if ($detailStatus==='not_configured'&&$report->status!=='skipped') return false;
        if ($report->status==='skipped') {
            // An individual skipped check means no probe was configured.
            // An aggregate with no verified check is not a successful leaf.
            if (!$report->healthy||$report->checks!==[]) return false;
            if ($detailStatus!==null&&$detailStatus!=='not_configured') return false;
        }
        if ($report->checks===[]) {
            // An empty aggregate cannot masquerade as verified readiness.
            foreach (['total_checks','failed_checks','passed_checks','skipped_checks'] as $key) {
                if (array_key_exists($key,$report->details)) return false;
            }
            return true;
        }
        if (!array_is_list($report->checks)||count($report->checks)>$budget) return false;
        $passed=0;$failed=0;$skipped=0;
        foreach ($report->checks as $child) {
            if (!$child instanceof self||!self::isConsistent($child,$budget,$depth+1)) return false;
            if ($child->status==='skipped') ++$skipped;
            elseif ($child->healthy) ++$passed;
            else ++$failed;
        }
        $expected=$failed>0?'unhealthy':($passed>0?'healthy':'skipped');
        if ($report->status!==$expected||$report->healthy!==($expected==='healthy')) return false;
        foreach (['total_checks'=>count($report->checks),'passed_checks'=>$passed,'failed_checks'=>$failed,'skipped_checks'=>$skipped] as $key=>$value) {
            if (array_key_exists($key,$report->details)&&$report->details[$key]!==$value) return false;
        }
        return true;
    }

    public static function aggregate(string $name,array $checks):self
    {
        $reasons=[];$failed=0;$skipped=0;$passed=0;
        foreach ($checks as $check) {
            if (!$check instanceof self) { throw new \InvalidArgumentException('Invalid health child report.'); }
            if ($check->status==='skipped'&&$check->healthy) { ++$skipped; }
            elseif ($check->healthy) { ++$passed; }
            if (!$check->healthy) {
                ++$failed;
                foreach ($check->reasons?:['unknown'] as $reason) { $reasons[]=$check->name.':'.$reason; }
            }
        }
        $status=$failed>0?'unhealthy':($passed>0?'healthy':'skipped');
        return new self($name,$failed===0&&$passed>0,$reasons,[
            'total_checks'=>count($checks),'failed_checks'=>$failed,'passed_checks'=>$passed,'skipped_checks'=>$skipped,
        ],$checks,$status);
    }
}
