<?php

declare(strict_types=1);

namespace kim\present\utils\selectionvisualize\tests;

use kim\present\utils\selectionvisualize\Selection;
use kim\present\utils\selectionvisualize\SelectionBlockData;
use kim\present\utils\selectionvisualize\SelectionVisualizeUtils;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\BlockActorDataPacket;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\UpdateBlockPacket;
use pocketmine\player\Player;
use pocketmine\world\World;
use RuntimeException;

#[CoversNothing]
final class SelectionTest extends TestCase{
    /** @var list<array{Player, ClientboundPacket}> */
    private array $sent = [];

    protected function setUp() : void{
        $this->sent = [];
    }

    private function mockPlayer() : TestPlayer&Stub{
        $player = self::createStub(TestPlayer::class);
        $session = self::createStub(NetworkSession::class);
        $session->method('sendDataPacket')->willReturnCallback(function(ClientboundPacket $packet) use ($player) : bool{
            $this->sent[] = [$player, $packet];
            return true;
        });
        $player->method('getNetworkSession')->willReturn($session);
        return $player;
    }

    /** @return list<UpdateBlockPacket> structure block packets sent so far */
    private function structures() : array{
        $id = SelectionVisualizeUtils::getBlockNetworkId();
        $packets = [];
        foreach($this->sent as [, $packet]){
            if($packet instanceof UpdateBlockPacket && $packet->blockRuntimeId === $id){
                $packets[] = $packet;
            }
        }
        return $packets;
    }

    private function lastStructureY() : int{
        $structures = $this->structures();
        self::assertNotSame([], $structures);
        return $structures[count($structures) - 1]->blockPosition->getY();
    }

    /** @return int number of real block (restore) packets sent so far */
    private function restores() : int{
        $count = 0;
        foreach($this->sent as [, $packet]){
            if($packet instanceof UpdateBlockPacket && $packet->blockRuntimeId === 5){
                ++$count;
            }
        }
        return $count;
    }

    private function world() : World{
        $world = self::createStub(World::class);
        $world->method('isLoaded')->willReturn(true);
        $world->method('createBlockUpdatePackets')->willReturnCallback(
            fn(array $blocks) => [UpdateBlockPacket::create(
                \pocketmine\network\mcpe\protocol\types\BlockPosition::fromVector3($blocks[0]), 5,
                UpdateBlockPacket::FLAG_NETWORK, UpdateBlockPacket::DATA_LAYER_NORMAL
            )]
        );
        return $world;
    }

    private function player(World $world, bool $connected = true) : Player{
        $current = $world;
        $player = $this->mockPlayer();
        $player->method('getWorld')->willReturnCallback(function() use (&$current){ return $current; });
        $player->method('isConnected')->willReturnCallback(function() use (&$connected){ return $connected; });
        return $player;
    }

    public function testMinMax() : void{
        $s = new Selection(new Vector3(5, 10, -3), new Vector3(-2, 20, 4));
        self::assertEquals(new Vector3(-2, 10, -3), $s->getMin());
        self::assertEquals(new Vector3(5, 20, 4), $s->getMax());
        $f = new Selection(new Vector3(-0.5, 0, 0), new Vector3(1.5, 0, 0));
        self::assertEquals(-1, $f->getMin()->x);
        self::assertEquals(1, $f->getMax()->x);
    }

    public function testSendToPacketsAndNbt() : void{
        $world = $this->world();
        $player = $this->player($world);
        $s = new Selection(new Vector3(10, 70, 20), new Vector3(12, 73, 25));
        $s->sendTo($player);

        self::assertTrue($s->hasViewer($player));
        self::assertCount(2, $this->sent);
        [[$p, $update], [, $actor]] = $this->sent;
        self::assertSame($player, $p);
        self::assertInstanceOf(UpdateBlockPacket::class, $update);
        self::assertInstanceOf(BlockActorDataPacket::class, $actor);
        self::assertSame(10, $update->blockPosition->getX());
        self::assertSame(World::Y_MIN, $update->blockPosition->getY());
        self::assertSame(20, $update->blockPosition->getZ());

        $nbt = $actor->nbt->getRoot();
        self::assertSame(1, $nbt->getByte('showBoundingBox'));
        self::assertSame(3, $nbt->getInt('xStructureSize'));
        self::assertSame(4, $nbt->getInt('yStructureSize'));
        self::assertSame(6, $nbt->getInt('zStructureSize'));
        self::assertSame(0, $nbt->getInt('xStructureOffset'));
        self::assertSame(70 - World::Y_MIN, $nbt->getInt('yStructureOffset'));
        self::assertSame(0, $nbt->getInt('zStructureOffset'));
    }

    public function testSlotAllocationAndRelease() : void{
        $world = $this->world();
        $player = $this->player($world);
        $a = new Selection(new Vector3(0, 70, 0), new Vector3(1, 71, 1));
        $b = new Selection(new Vector3(0, 80, 0), new Vector3(1, 81, 1));
        $a->sendTo($player);
        $b->sendTo($player);
        self::assertSame(World::Y_MIN, $this->structures()[0]->blockPosition->getY());
        self::assertSame(World::Y_MIN + 1, $this->structures()[1]->blockPosition->getY());

        // resending reuses the freed slot after restore
        $a->sendTo($player);
        self::assertSame(World::Y_MIN, $this->lastStructureY());

        $a->restoreFrom($player);
        self::assertFalse($a->hasViewer($player));
        $c = new Selection(new Vector3(0, 90, 0), new Vector3(1, 91, 1));
        $c->sendTo($player);
        self::assertSame(World::Y_MIN, $this->lastStructureY());
    }

    public function testRestoreSendsRealBlock() : void{
        $world = $this->world();
        $player = $this->player($world);
        $s = new Selection(new Vector3(0, 70, 0), new Vector3(0, 70, 0));
        $s->sendTo($player);
        $s->restoreFrom($player);
        self::assertSame(1, $this->restores());
        $s->restoreFrom($player);
        self::assertSame(1, $this->restores());
    }

    public function testRestoreAfterWorldChangeOnlyReleasesSlot() : void{
        $world = $this->world();
        $other = $this->world();
        $current = $world;
        $player = $this->mockPlayer();
        $player->method('getWorld')->willReturnCallback(function() use (&$current){ return $current; });
        $player->method('isConnected')->willReturn(true);

        $s = new Selection(new Vector3(0, 70, 0), new Vector3(0, 70, 0));
        $s->sendTo($player);
        $current = $other;
        $s->restoreFrom($player);
        self::assertSame(0, $this->restores(), 'no restore packet for the other world');
        self::assertFalse($s->hasViewer($player));

        $t = new Selection(new Vector3(0, 70, 0), new Vector3(0, 70, 0));
        $t->sendTo($player);
        self::assertSame(World::Y_MIN, $this->lastStructureY(), 'slot was released');
    }

    public function testSlotsAreSeparatePerWorld() : void{
        $w1 = $this->world();
        $w2 = $this->world();
        $current = $w1;
        $player = $this->mockPlayer();
        $player->method('getWorld')->willReturnCallback(function() use (&$current){ return $current; });
        $player->method('isConnected')->willReturn(true);

        $a = new Selection(new Vector3(0, 70, 0), new Vector3(0, 70, 0));
        $b = new Selection(new Vector3(0, 70, 0), new Vector3(0, 70, 0));
        $a->sendTo($player);
        $current = $w2;
        $b->sendTo($player);
        self::assertSame(World::Y_MIN, $this->structures()[1]->blockPosition->getY());
    }

    public function testForgetAndReleaseAll() : void{
        $world = $this->world();
        $player = $this->player($world);
        $a = new Selection(new Vector3(0, 70, 0), new Vector3(0, 70, 0));
        $a->sendTo($player);
        $a->forget($player);
        self::assertFalse($a->hasViewer($player));
        self::assertCount(2, $this->sent, 'forget sends nothing');

        $b = new Selection(new Vector3(0, 70, 0), new Vector3(0, 70, 0));
        $c = new Selection(new Vector3(0, 70, 0), new Vector3(0, 70, 0));
        $b->sendTo($player);
        $c->sendTo($player);
        self::assertSame(World::Y_MIN + 1, $this->lastStructureY());
        Selection::releaseAll($player);
        $d = new Selection(new Vector3(0, 70, 0), new Vector3(0, 70, 0));
        $d->sendTo($player);
        self::assertSame(World::Y_MIN, $this->lastStructureY());
    }

    public function testNewPlayerObjectDoesNotInheritSlots() : void{
        $world = $this->world();
        $a = new Selection(new Vector3(0, 70, 0), new Vector3(0, 70, 0));
        $p1 = $this->player($world);
        $a->sendTo($p1);
        unset($p1);
        gc_collect_cycles();
        $p2 = $this->player($world);
        $b = new Selection(new Vector3(0, 70, 0), new Vector3(0, 70, 0));
        $b->sendTo($p2);
        self::assertSame(World::Y_MIN, $this->lastStructureY());
    }

    public function testRestoreFromAll() : void{
        $world = $this->world();
        $p1 = $this->player($world);
        $p2 = $this->player($world);
        $s = new Selection(new Vector3(0, 70, 0), new Vector3(0, 70, 0));
        $s->sendTo($p1);
        $s->sendTo($p2);
        $s->restoreFromAll();
        self::assertFalse($s->hasViewer($p1));
        self::assertFalse($s->hasViewer($p2));
        self::assertSame(2, $this->restores());
    }

    public function testSizeIsNotClamped() : void{
        $world = $this->world();
        $player = $this->player($world);
        $s = new Selection(new Vector3(0, 0, 0), new Vector3(200, 99, 63));
        $s->sendTo($player);
        $actor = $this->sent[1][1];
        self::assertInstanceOf(BlockActorDataPacket::class, $actor);
        $nbt = $actor->nbt->getRoot();
        self::assertSame(201, $nbt->getInt('xStructureSize'));
        self::assertSame(100, $nbt->getInt('yStructureSize'));
        self::assertSame(64, $nbt->getInt('zStructureSize'));
    }

    public function testFullColumnThrows() : void{
        $world = $this->world();
        $player = $this->player($world);
        $keep = [];
        $count = World::Y_MAX - World::Y_MIN;
        for($i = 0; $i < $count; ++$i){
            $keep[$i] = new Selection(new Vector3(0, 70, 0), new Vector3(0, 70, 0));
            $keep[$i]->sendTo($player);
        }
        $this->expectException(RuntimeException::class);
        (new Selection(new Vector3(0, 70, 0), new Vector3(0, 70, 0)))->sendTo($player);
    }
}
